<?php

namespace MaplePHP\Unitary\Console\Services;

use Composer\Semver\Semver;
use Composer\Semver\VersionParser;
use Error;
use InvalidArgumentException;
use JsonException;
use MaplePHP\Cache\Cache;
use MaplePHP\Cache\Handlers\FileSystemHandler;
use MaplePHP\Http\Client;
use MaplePHP\Http\Request;
use MaplePHP\Unitary\Console\Enum\Severity;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * @api Inspect Composer dependencies and advisories outside the CLI.
 *
 * @psalm-type LockedPackage = array{package: string, version: string}
 * @psalm-type Advisory = array{
 *     affectedVersions: string, advisoryId?: ?string, cve?: ?string, link?: ?string, title?: ?string,
 *     severity?: ?string, reportedAt?: ?string, packageName?: ?string
 * }
 * @psalm-type Finding = array{
 *     package: string, version: string, id: string, title: string, link: string,
 *     severity: Severity|'Unknown', severityIndex: int, reportedAt: string
 * }
 */
class AuditService
{
    public const SEVERITY_TEST_PACKAGES = false;

    private const CACHE_VERSION = 1;
    private const CACHE_TTL = 3600;
    private const PACKAGE_NAME = '~^[a-z0-9](?:[_.-]?[a-z0-9]+)*/[a-z0-9](?:(?:[_.]|-{1,2})?[a-z0-9]+)*$~iD';

    private string|false $workingDirectory;

    public function __construct()
    {
        $this->workingDirectory = getcwd();
    }

    public function withWorkingDirectory(string $directory): self
    {
        $service = clone $this;
        $service->workingDirectory = $directory;
        return $service;
    }

    /**
     * Get the runtime and development dependencies from the project's Composer lockfile.
     *
     * @return list<LockedPackage>
     */
    public function dependencyCheck(): array
    {
        $path = $this->projectDirectory() . '/composer.lock';
        if (!is_file($path)) {
            throw new RuntimeException("Could not locate composer.lock at $path. Run composer install or update.");
        }
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException("Could not read composer.lock at $path.");
        }
        try {
            $decoded = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("Invalid composer.lock at $path: " . $exception->getMessage(), 0, $exception);
        }

        $lock = $decoded instanceof stdClass ? (array) $decoded : [];
        $runtime = $lock['packages'] ?? null;
        $development = array_key_exists('packages-dev', $lock) ? $lock['packages-dev'] : [];
        if (!is_array($runtime) || !is_array($development)) {
            throw new RuntimeException("Invalid composer.lock at $path: expected package lists.");
        }

        $parser = new VersionParser();
        $packages = [];
        foreach ([...$runtime, ...$development] as $package) {
            $details = $package instanceof stdClass ? (array) $package : [];
            $name = $details['name'] ?? null;
            $version = $details['version'] ?? null;
            if (!is_string($name) || !preg_match(self::PACKAGE_NAME, $name) || !is_string($version)) {
                throw new RuntimeException("Invalid composer.lock at $path: expected a package name and version.");
            }
            try {
                $parser->normalize($version);
            } catch (InvalidArgumentException|RuntimeException $exception) {
                throw new RuntimeException(
                    "Invalid composer.lock at $path: invalid version for $name.", 0, $exception
                );
            }
            $key = strtolower($name);
            if (isset($packages[$key])) {
                throw new RuntimeException("Invalid composer.lock at $path: duplicate package $name.");
            }
            $packages[$key] = [
                'package' => $name,
                'version' => ltrim($version, 'v'),
            ];
        }

        return array_values($packages);
    }

    /**
     * Get the advisories that affect versions recorded in the lockfile.
     *
     * @return list<Finding>
     */
    public function getSeverities(): array
    {
        $packages = $this->dependencyCheck();
        if ($packages === []) {
            return [];
        }

        $hits = $this->getHits($this->getAdvisories($packages), $packages);
        usort(
            $hits,
            /**
             * @param Finding $a
             * @param Finding $b
             */
            static fn (array $a, array $b): int => $a['severityIndex'] <=> $b['severityIndex']
        );
        return $hits;
    }

    /**
     * Cache advisories by project and queried names. The installed versions are matched on each run.
     *
     * @param list<LockedPackage> $packages
     * @return array<string, list<Advisory>>
     */
    protected function getAdvisories(array $packages): array
    {
        $names = array_unique(array_map('strtolower', array_column($packages, 'package')));
        sort($names, SORT_STRING);
        $key = 'packagist-' . hash('sha256', $this->projectDirectory() . "\0" . implode("\0", $names));
        $cache = $this->cache();
        try {
            $cached = @$cache?->get($key);
            if (is_array($cached) && ($cached['version'] ?? null) === self::CACHE_VERSION) {
                $advisories = $cached['advisories'] ?? null;
                $fetchedAt = $cached['fetchedAt'] ?? null;
                $now = time();
                // Cache handlers can store entries without expiry. Verify the response age as well.
                if (is_array($advisories) && is_int($fetchedAt) && $fetchedAt <= $now &&
                    $fetchedAt > $now - self::CACHE_TTL) {
                    $this->validateAdvisories($advisories, $names);
                    return $advisories;
                }
            }
        } catch (Throwable) {
            // An unreadable or invalid cache entry is a miss. Only a fresh response can replace it.
        }

        $advisories = $this->cveLookUpRequest($packages);
        $this->validateAdvisories($advisories, $names);
        try {
            @$cache?->set($key, [
                'version' => self::CACHE_VERSION,
                'fetchedAt' => time(),
                'advisories' => $advisories,
            ], self::CACHE_TTL);
        } catch (Throwable) {
            // A cache write is optional once the response is verified.
        }
        return $advisories;
    }

    /**
     * Fetch advisory lists from the Packagist API. Packagist can omit package names with no data.
     *
     * @param list<LockedPackage> $packages
     * @return array<string, list<mixed>>
     */
    protected function cveLookUpRequest(array $packages): array
    {
        $names = array_values(array_unique(array_map('strtolower', array_column($packages, 'package'))));
        $advisories = [];
        // Bounded batches keep the request URLs small for projects with many dependencies.
        foreach (array_chunk($names, 50) as $batch) {
            $query = http_build_query(['packages' => $batch], '', '&', PHP_QUERY_RFC3986);
            $request = new Request('GET', 'https://packagist.org/api/security-advisories/?' . $query, [
                'Accept' => 'application/json',
            ]);
            try {
                $response = (new Client())->sendRequest($request);
            } catch (Error $exception) {
                if (extension_loaded('curl')) {
                    throw $exception;
                }
                throw new RuntimeException('The security audit requires the cURL extension.', 0, $exception);
            }
            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException("Packagist advisory request failed (HTTP {$response->getStatusCode()}).");
            }
            try {
                $decoded = json_decode((string) $response->getBody(), false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new RuntimeException('Invalid Packagist advisory JSON: ' . $exception->getMessage(), 0, $exception);
            }
            $data = $decoded instanceof stdClass ? (array) $decoded : [];
            $lists = $data['advisories'] ?? null;
            if ((!$lists instanceof stdClass && $lists !== []) || ($data['status'] ?? null) === 'error') {
                throw new RuntimeException('Invalid Packagist advisory response: expected a package map.');
            }
            foreach ((array) $lists as $name => $entries) {
                if (!is_string($name) || !in_array($name, $batch, true) || !is_array($entries) || !array_is_list($entries)) {
                    throw new RuntimeException("Invalid Packagist advisory list for $name.");
                }
                $advisories[$name] = array_map(
                    static fn ($entry) => $entry instanceof stdClass ? (array) $entry : $entry,
                    $entries
                );
            }
        }
        return $advisories;
    }

    /**
     * Match a complete Composer constraint once per advisory, even if multiple ranges apply.
     *
     * @param array<string, list<Advisory>> $advisories
     * @param list<LockedPackage> $packages
     * @return list<Finding>
     */
    protected function getHits(array $advisories, array $packages): array
    {
        $locked = [];
        foreach ($packages as $package) {
            $locked[strtolower($package['package'])] = $package;
        }

        $hits = [];
        foreach ($advisories as $name => $advisory) {
            $package = $locked[$name] ?? null;
            if ($package === null) {
                continue;
            }
            foreach ($advisory as $entry) {
                if (!Semver::satisfies($package['version'], $entry['affectedVersions'])) {
                    continue;
                }
                $severity = Severity::tryFrom(strtolower($entry['severity'] ?? ''));
                $hits[] = [
                    'package' => $package['package'],
                    'version' => $package['version'],
                    'id' => $entry['cve'] ?? $entry['advisoryId'] ?? $entry['link'] ?? $entry['title'] ?? 'Unknown',
                    'title' => $entry['title'] ?? '',
                    'link' => $entry['link'] ?? '',
                    'severity' => $severity ?? 'Unknown',
                    'severityIndex' => $severity?->index() ?? 0,
                    'reportedAt' => $entry['reportedAt'] ?? 'Unknown',
                ];
            }
        }
        return $hits;
    }

    /**
     * @param list<string> $names
     * @psalm-assert array<string, list<Advisory>> $advisories
     */
    private function validateAdvisories(array $advisories, array $names): void
    {
        $parser = new VersionParser();
        $requested = array_fill_keys($names, true);
        foreach ($advisories as $name => $entries) {
            if (!is_string($name) || !isset($requested[$name]) || !is_array($entries) || !array_is_list($entries)) {
                throw new RuntimeException("Invalid Packagist advisory list for $name.");
            }
            foreach ($entries as $entry) {
                $affectedVersions = is_array($entry) ? $entry['affectedVersions'] ?? null : null;
                if (!is_array($entry) || !is_string($affectedVersions) || trim($affectedVersions) === '') {
                    throw new RuntimeException("Invalid Packagist advisory for $name: expected affected versions.");
                }
                foreach (['advisoryId', 'cve', 'link', 'title', 'severity', 'reportedAt', 'packageName'] as $field) {
                    if (isset($entry[$field]) && !is_string($entry[$field])) {
                        throw new RuntimeException("Invalid Packagist advisory for $name: expected a string for $field.");
                    }
                }
                $packageName = $entry['packageName'] ?? null;
                if (is_string($packageName) && strtolower($packageName) !== $name) {
                    throw new RuntimeException("Invalid Packagist advisory for $name: package name does not match.");
                }
                try {
                    $parser->parseConstraints($affectedVersions);
                } catch (InvalidArgumentException|RuntimeException $exception) {
                    throw new RuntimeException("Invalid Packagist advisory for $name: invalid version constraint.", 0, $exception);
                }
            }
        }
    }

    private function projectDirectory(): string
    {
        $directory = $this->workingDirectory === false ? false : realpath($this->workingDirectory);
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('Could not resolve the working directory for the audit.');
        }
        $root = $directory;
        while (!is_file($root . '/composer.json') && !is_file($root . '/composer.lock')) {
            $parent = dirname($root);
            if ($parent === $root) {
                return $directory;
            }
            $root = $parent;
        }
        return $root;
    }

    private function cache(): ?Cache
    {
        if (!function_exists('posix_geteuid')) {
            return null;
        }
        $owner = posix_geteuid();
        $directory = sys_get_temp_dir() . '/maple-unitary-audit-' . $owner;
        if (is_link($directory) ||
            (!is_dir($directory) && !@mkdir($directory, 0700) && !is_dir($directory))) {
            return null;
        }
        // The cache handler reads serialized entries. Only use a directory private to this OS user.
        $permissions = @fileperms($directory);
        if ($permissions === false || ($permissions & 0077) !== 0 || @fileowner($directory) !== $owner) {
            return null;
        }

        return new Cache(new FileSystemHandler($directory));
    }
}
