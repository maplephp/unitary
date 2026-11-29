<?php

/**
 * FileIterator — Part of the MaplePHP Unitary Testing Library
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */
declare(strict_types=1);

namespace MaplePHP\Unitary\Discovery;

use ErrorException;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Throwable;
use UnexpectedValueException;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\Unit;

final class TestDiscovery
{
    private string $pattern = 'unitary-*.php';
    private ?string $nestedDirectoryPattern = null;
    private bool $verbose = false;
    private bool $failFast = false;
    private bool $smartSearch = false;
    /** @var list<array{string, bool}> */
    private array $exclude = [];
    private int $exitCode = 0;
    private static ?Unit $unitary = null;

    /**
     * Enable verbose flag which will show errors that should not always be visible
     *
     * @param bool $isVerbose
     * @return $this
     */
    public function enableVerbose(bool $isVerbose): self
    {
        $this->verbose = $isVerbose;
        return $this;
    }

    /**
     * Enable verbose flag which will show errors that should not always be visible
     *
     * @param bool $failFast
     * @return $this
     */
    public function enableFailFast(bool $failFast): self
    {
        $this->failFast = $failFast;
        return $this;
    }

    /**
     * If a directory has no matching tests, search parent directories up to the root.
     *
     * @param bool $smartSearch
     * @return $this
     */
    public function enableSmartSearch(bool $smartSearch): self
    {
        $this->smartSearch = $smartSearch;
        return $this;
    }

    /**
     * Exclude paths from file iteration
     *
     * @param string|array|null $exclude
     * @return $this
     */
    public function addExcludePaths(string|array|null $exclude): self
    {
        if ($exclude !== null) {
            $this->exclude = [];
            foreach (is_string($exclude) ? explode(',', $exclude) : $exclude as $path) {
                $path = $this->normalizePattern(trim((string)$path, " \t\n\r\0\x0B\"'"));
                $directoryOnly = str_ends_with($path, '/');
                $path = rtrim($path, '/');
                if ($path !== '') {
                    $this->exclude[] = [$path, $directoryOnly];
                }
            }
        }
        return $this;
    }

    /**
     * Change the default test discovery pattern from `unitary-*.php` to a custom pattern.
     *
     * Match filename globs against the basename and paths against the search-relative path.
     * A directory pattern such as `tests/` finds PHP files in matching directories at any depth.
     *
     * @param ?string $pattern A null value leaves the current pattern unchanged.
     * @return $this
     */
    public function setDiscoverPattern(?string $pattern): self
    {
        if ($pattern !== null) {
            $pattern = $this->normalizePattern($pattern);
            if (str_ends_with(strtolower($pattern), '.php')) {
                $this->pattern = $pattern;
                $this->nestedDirectoryPattern = null;
            } else {
                $this->pattern = rtrim($pattern, '/') . '/*.php';
                $this->nestedDirectoryPattern = '*/' . $this->pattern;
            }
        }
        return $this;
    }

    /**
     * Get expected exit code
     *
     * @return int
     */
    public function getExitCode(): int
    {
        return $this->exitCode;
    }

    /**
     * Will Execute all unitary test files
     *
     * @param string $path
     * @param string|bool $rootDir Base for relative test paths and boundary for smart search.
     * @param callable|null $callback
     * @return void
     * @throws BlunderErrorException
     * @throws BlunderSoftException
     * @throws ErrorException
     * @throws Throwable
     */
    public function executeAll(string $path, string|bool $rootDir = false, ?callable $callback = null): void
    {
        $previousUnit = self::$unitary;
        Unit::beginRun();
        try {
            $root = false;
            if (is_string($rootDir)) {
                $root = realpath($rootDir);
                if ($root === false || !is_dir($root)) {
                    throw new RuntimeException("Project directory \"$rootDir\" does not exist.");
                }
                $path = Helpers::resolvePath($path, $root);
            }
            $files = $this->findFiles($path, $root);
            if ($files === [] && $this->verbose) {
                throw new BlunderSoftException("Unitary could not find any test files matching the pattern \"" .
                    $this->pattern . "\" for path \"$path\".");
            }
            $callback ??= static fn(string $file): Unit => (new Unit())->setFile($file);
            foreach ($files as $file) {
                $instance = $callback($file);
                if (!$instance instanceof Unit) {
                    throw new UnexpectedValueException('Callable must return ' . Unit::class);
                }
                self::$unitary = $instance;
                $this->executeUnitFile($file, $instance);
            }
            $this->exitCode = (int)!Unit::isSuccessful();
        } catch (Throwable $exception) {
            $this->exitCode = 1;
            throw $exception;
        } finally {
            self::$unitary = $previousUnit;
            Unit::endRun();
        }
    }

    /**
     * Prepares a callable that will include and execute a unit test file in isolation.
     *
     * The static loader keeps the runner instance and its local variables out of the test file.
     *
     * @param string $file The full path to the test file to require.
     * @return void
     * @throws BlunderErrorException
     * @throws ErrorException
     * @throws Throwable
     */
    private function executeUnitFile(string $file, Unit $active): void
    {
        $verbose = $this->verbose;

        try {
            $unitInst = self::isolateRequire($file);
            if ($unitInst instanceof Unit) {
                $active = $unitInst->inheritConfigs($active);
                self::$unitary = $active;
            }
        } catch (Throwable $exception) {
            if ($this->failFast) {
                throw $exception;
            }
            $active->addFileError($exception);
        }
        $ok = $active->execute();

        if (!$ok && $verbose && !$active->isDisabled()) {
			throw new BlunderSoftException("Could not find any tests inside the test file: $file\n\nPossible causes:\n" .
				"  • There are no test in test group/case.\n" .
				"  • Unitary could not locate the Unit instance.\n" .
				"  • You did not use the `group()` function.\n" .
				"  • You created a new Unit in the test file but did not return it at the end.\n\n", 0, 0, $file);
        }

    }

    /**
     * Isolate the required file and keep $this out of scope
     *
     * @param string $file
     * @return mixed
     */
    private static function isolateRequire(string $file): mixed
    {
        // A file can disappear after discovery, before its turn to run.
        if (!is_file($file)) {
            throw new RuntimeException("Test file \"$file\" does not exist.");
        }
        return require $file;
    }

    /**
     * Find explicit test files or search within the requested directory.
     * @return list<string>
     */
    private function findFiles(string $path, string|false $rootDir): array
    {
        $directory = realpath($path);
        if ($directory === false) {
            throw new RuntimeException("Test path \"$path\" does not exist.");
        }

        $rootPrefix = $rootDir === false ? null : rtrim($rootDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (is_file($directory)) {
            $isPhp = strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'php';
            // A matching test file remains a single-file run with smart search enabled.
            if ($isPhp && (!$this->smartSearch || $this->matchesTestFile($path, $directory, $rootPrefix))) {
                return [$directory];
            }
            if (!$this->smartSearch) {
                throw new RuntimeException("Test file \"$path\" must be a PHP file.");
            }
            // An editor can supply a source file as the starting point for smart search.
            $directory = dirname($directory);
        }
        if (!is_dir($directory)) {
            throw new RuntimeException("Test path \"$path\" must be a directory or PHP file.");
        }

        // A target outside the project may be scanned directly, with no upward search.
        while (true) {
            $files = $this->scanDirectory($directory);
            if ($files !== [] || !$this->smartSearch || $rootPrefix === null || $directory === $rootDir ||
                !str_starts_with($directory, $rootPrefix)) {
                return $files;
            }
            $directory = dirname($directory);
        }
    }

    private function matchesTestFile(string $path, string $realPath, ?string $rootPrefix): bool
    {
        if (str_contains($this->pattern, '/') && $rootPrefix !== null && str_starts_with($realPath, $rootPrefix)) {
            return $this->matchesPattern($this->relativePath($realPath, strlen($rootPrefix)), basename($rootPrefix));
        }
        return $this->matchesPattern(basename($path), basename(dirname($realPath)));
    }

    private function matchesPattern(string $name, string $searchDirectoryName): bool
    {
        return fnmatch($this->pattern, $name) ||
            ($this->nestedDirectoryPattern !== null && (fnmatch($this->nestedDirectoryPattern, $name) ||
                fnmatch($this->pattern, $searchDirectoryName . '/' . $name)));
    }

    /**
     * Skip excluded directories before descending, keeping the filesystem iteration order.
     * @return list<string>
     */
    private function scanDirectory(string $path): array
    {
        if (str_contains($path . DIRECTORY_SEPARATOR, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR)) {
            return [];
        }

        $vendors = Helpers::vendorDirectories();
        foreach ($vendors as $vendor => $_) {
            if ($path === $vendor || str_starts_with($path, $vendor . DIRECTORY_SEPARATOR)) {
                return [];
            }
        }

        $pathLength = strlen(rtrim($path, DIRECTORY_SEPARATOR)) + 1;
        $relativePaths = str_contains($this->pattern, '/');
        $searchDirectoryName = basename($path);
        $directories = new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::CURRENT_AS_FILEINFO | RecursiveDirectoryIterator::SKIP_DOTS);
        $filtered = new RecursiveCallbackFilterIterator($directories, function (SplFileInfo|string $file) use ($pathLength, $vendors): bool {
            if (!$file instanceof SplFileInfo) {
                return false;
            }
            if (isset($vendors[$file->getPathname()]) || ($file->getFilename() === 'vendor' && $file->isDir())) {
                return false;
            }
            return $this->exclude === [] || !$this->isExcluded($file, $pathLength);
        });

        $files = [];
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator($filtered) as $file) {
            $name = $relativePaths ? $this->relativePath($file->getPathname(), $pathLength) : $file->getFilename();
            if ($this->matchesPattern($name, $searchDirectoryName) && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    private function isExcluded(SplFileInfo $file, int $pathLength): bool
    {
        $path = $this->relativePath($file->getPathname(), $pathLength);
        foreach ($this->exclude as [$pattern, $directoryOnly]) {
            if (fnmatch($pattern, $path) && (!$directoryOnly || $file->isDir())) {
                return true;
            }
        }
        return false;
    }

    private function relativePath(string $path, int $pathLength): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($path, $pathLength));
    }

    private function normalizePattern(string $pattern): string
    {
        $pattern = ltrim(str_replace(DIRECTORY_SEPARATOR, '/', $pattern), '/');
        return str_starts_with($pattern, './') ? substr($pattern, 2) : $pattern;
    }

    /**
     * Get instance of Unit class
     *
     * This is primary used to access the main test Unit instance that is
     * pre-initialized for each test file. Is used by shortcut function like `group()`
     *
     * @param bool $initIfNull
     * @return Unit|null
     */
    public static function getUnitaryInst(bool $initIfNull = false): ?Unit
    {
        if ($initIfNull && self::$unitary === null) {
            self::$unitary = new Unit();
        }
        return self::$unitary;
    }
}
