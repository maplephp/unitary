<?php

/**
 * Unit — Part of the MaplePHP Unitary CodeCoverage
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */

declare(strict_types=1);

namespace MaplePHP\Unitary\Support\TestUtils;

use BadMethodCallException;
use MaplePHP\Unitary\Support\Helpers;
use InvalidArgumentException;
use MaplePHP\Unitary\Console\Enum\CoverageIssue;

/** @api */
class CodeCoverage
{
    private string $projectRootDir;
    private bool $collecting = false;
    private CoverageIssue $coverageIssue = CoverageIssue::None;
    /** @var array<string, array<int, int>>|null */
    private ?array $data = null;
    private string $path;
    /** @var list<string> */
    private array $exclude = [];
    /** @var array<int, string> */
    private const DEFAULT_EXCLUDED_FILES = [
        "vendor",
        "tests",
        "test",
        "unitary-*",
        "unit-tests",
        "spec",
        "bin",
        "public",
        "storage",
        "bootstrap",
        "resources",
        "database",
        "config",
        "node_modules",
        "coverage-report",
        // Exclude below to protect against edge cases
        // (like someone accidentally putting a .php file in .github/scripts/ and including it)
        ".idea",
        ".vscode",
        ".git",
        ".github"
    ];

    public function __construct(?string $projectRootDir = null)
    {
        $directory = realpath($projectRootDir ?? '.');
        if ($directory === false || !is_dir($directory)) {
            throw new InvalidArgumentException("Coverage project directory does not exist.");
        }
        $this->projectRootDir = $directory;
        $this->path = $directory;
        $this->exclude([]);
    }

    /**
     * Check if Xdebug is enabled
     *
     * @return bool
     */
    public function hasXdebug(): bool
    {
        if (!function_exists('xdebug_info')) {
            $this->coverageIssue = CoverageIssue::MissingXdebug;
            return false;
        }
        return true;
    }

    /**
     * Check if Xdebug has coverage mode enabled.
     *
     * @return bool
     */
    public function hasXdebugCoverage(): bool
    {
        if (!$this->hasXdebug()) {
            return false;
        }
        // XDEBUG_MODE can override the INI value for the running process.
        if (version_compare((string)phpversion('xdebug'), '3.1', '>=')) {
            $modes = xdebug_info('mode');
        } else {
            $mode = getenv('XDEBUG_MODE');
            if ($mode === false || $mode === '' || $mode === '0') {
                $mode = (string)ini_get('xdebug.mode');
            }
            $modes = explode(',', $mode);
        }
        if (!is_array($modes) || !in_array('coverage', $modes, true)) {
            $this->coverageIssue = CoverageIssue::MissingCoverage;
            return false;
        }
        return true;
    }

    /**
     * Add files and directories to be excluded from coverage.
     *
     * By default, this method includes a set of common files and directories
     * that are typically excluded. To override and reset the list completely,
     * pass `true` as the second argument.
     *
     * @param list<string> $exclude Additional files or directories to exclude.
     * @param bool $reset If true, replaces the default excluded list instead of merging with it.
     * @return void
     */
    public function exclude(array $exclude, bool $reset = false): void
    {
        $this->exclude = $exclude;
        if (!$reset) {
            $this->exclude = array_merge(self::DEFAULT_EXCLUDED_FILES, $exclude);
            $prefix = rtrim($this->projectRootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            foreach (Helpers::vendorDirectories() as $directory => $_) {
                if (str_starts_with($directory, $prefix)) {
                    $this->exclude[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($directory, strlen($prefix)));
                }
            }
        }
    }

    /**
     * Start coverage listening
     *
     * @psalm-suppress UndefinedFunction
     * @psalm-suppress UndefinedConstant
     * @param string|null $path (start path to include from)
     * @return void
     */
    public function start(?string $path = null): void
    {
        if ($this->collecting) {
            throw new BadMethodCallException("Code coverage is already running.");
        }
        $path ??= $this->projectRootDir;
        $source = realpath($path);
        if ($source === false) {
            throw new InvalidArgumentException("Coverage path does not exist: " . $path);
        }
        $this->path = $source;
        $this->data = [];
        $this->coverageIssue = CoverageIssue::None;
        if (!$this->hasXdebugCoverage()) {
            return;
        }
        if (xdebug_code_coverage_started()) {
            $this->coverageIssue = CoverageIssue::AlreadyRunning;
            return;
        }
        xdebug_start_code_coverage((int)XDEBUG_CC_UNUSED | (int)XDEBUG_CC_DEAD_CODE);
        $this->collecting = true;
    }

    /**
     * End coverage listening
     *
     * @psalm-suppress UndefinedFunction
     * @noinspection PhpUndefinedFunctionInspection
     *
     * @return void
     */
    public function end(): void
    {
        if ($this->data === null) {
            throw new BadMethodCallException("You must start code coverage before you can end it");
        }
        if ($this->collecting) {
            try {
                // This collector starts Xdebug without branch checking, so each file maps line numbers to statuses.
                /** @var array<string, array<int, int>> $lines */
                $lines = xdebug_get_code_coverage();
                $this->data = $lines;
            } finally {
                xdebug_stop_code_coverage();
                $this->collecting = false;
            }
        }
    }

    /**
     * This is a simple exclude checker used to exclude a file, directories or files in a pattern
     * with the help of wildcard, for example, "unitary-*" will exclude all files with prefix unitary.
     *
     * @param string $file
     * @return bool
     */
    protected function excludePattern(string $file): bool
    {
        $prefix = rtrim($this->projectRootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $relative = str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file;
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', $relative);
        foreach ($this->exclude as $pattern) {
            if (fnmatch($pattern, basename($relative)) ||
                str_contains('/' . $relative . '/', '/' . trim($pattern, '/') . '/')) {
                return true;
            }
        }
        return false;
    }

    /**
     * A test file or excluded test directory measures the project's source. An
     * included directory keeps its historical role as a narrower coverage scope.
     */
    public function sourceDirectoryForTests(string|false $testPath): string
    {
        if ($testPath !== false && $testPath !== $this->projectRootDir && is_dir($testPath) && !$this->excludePattern($testPath)) {
            return $testPath;
        }
        return $this->projectRootDir;
    }

    /**
     * Get a Coverage result, will return false if there is an error
     *
     * @return array{totalLines: int, executedLines: int, percent: float|int}|false
     */
    public function getResponse(): array|false
    {
        if ($this->hasIssue()) {
            return false;
        }
        if ($this->data === null || $this->collecting) {
            throw new BadMethodCallException("End code coverage before requesting the report.");
        }
        $prefix = rtrim($this->path, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $totalLines = 0;
        $executedLines = 0;
        foreach ($this->data as $file => $lines) {
            // Ignore generated code and sibling directories with a common name prefix.
            if (($file !== $this->path && !str_starts_with($file, $prefix)) || !is_file($file) || $this->excludePattern($file)) {
                continue;
            }
            foreach ($lines as $status) {
                if ($status === -2) {
                    continue;
                }
                $totalLines++;
                if ($status === 1) {
                    $executedLines++;
                }
            }
        }
        $percent = $totalLines > 0 ? round((float)($executedLines / $totalLines) * 100.0, 2) : 0;
        return [
            'totalLines' => $totalLines,
            'executedLines' => $executedLines,
            'percent' => $percent
        ];
    }

    /**
     * Get raw data
     *
     * @return array<string, array<int, int>>
     */
    public function getRawData(): array
    {
        return $this->data ?? [];
    }

    /**
     * @return CoverageIssue
     */
    public function getIssue(): CoverageIssue
    {
        return $this->coverageIssue;
    }

    /**
     * Check if error exists
     *
     * @return bool
     */
    public function hasIssue(): bool
    {
        return $this->coverageIssue !== CoverageIssue::None;
    }
}
