<?php

/**
 * Helpers — Part of the MaplePHP Unitary Testing Library
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */
declare(strict_types=1);

namespace MaplePHP\Unitary\Support;

use Closure;
use Composer\Autoload\ClassLoader;
use ErrorException;
use ReflectionFunction;
use RuntimeException;
use Exception;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Handlers\CliHandler;
use MaplePHP\DTO\Format\Str;

final class Helpers
{
    /**
     * Bind anonymous instance callbacks while preserving the receiver of named callables.
     */
    public static function bindCallback(Closure $callback, object $instance): Closure
    {
        $function = new ReflectionFunction($callback);
        if ($function->isStatic() || !$function->isAnonymous()) {
            return $callback;
        }
        return $callback->bindTo($instance) ?? throw new RuntimeException("Cannot bind the test callback.");
    }

    /** @return array<string, true> Absolute Composer dependency directories visible to the active autoloaders. */
    public static function vendorDirectories(): array
    {
        $directories = [];
        if (method_exists(ClassLoader::class, 'getRegisteredLoaders')) {
            foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $path) {
                $directory = realpath($path);
                if ($directory !== false) {
                    $directories[$directory] = true;
                }
            }
        }
        return $directories;
    }

    /**
     * Locate the project that owns the working directory of a CLI invocation.
     */
    public static function projectDirectory(string $directory): string
    {
        $resolved = realpath($directory);
        if ($resolved !== false) {
            $directory = $resolved;
        }
        $current = $directory;
        while (true) {
            if (is_file($current . '/composer.json') || is_file($current . '/unitary.config.php')) {
                return $current;
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return $directory;
            }
            $current = $parent;
        }
    }

    /**
     * Resolve a user-supplied path against its base directory before checking the filesystem.
     */
    public static function resolvePath(string $path, string $directory): string
    {
        if ($path === '') {
            return $directory;
        }
        if ($directory === '' || str_starts_with($path, '/') ||
            (DIRECTORY_SEPARATOR === '\\' && (str_starts_with($path, '\\') || preg_match('~^[a-z]:[/\\\\]~i', $path)))) {
            return $path;
        }
        return rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
    }

    public static function testPath(string $workingDir, string $projectDir, ?string $requested, ?string $configured): string
    {
        if ($requested !== null) {
            return self::resolvePath($requested, $workingDir);
        }
        return $configured === null ? $workingDir : self::resolvePath($configured, $projectDir);
    }

    /**
     * Convert bytes to megabytes and return as a string with fixed precision.
     *
     * Note: 1 MB = 1024 * 1024 bytes
     *
     * @param int $memoryInByte Memory size in bytes.
     * @return string Memory size in megabytes
     */
    public static function byteToMegabyte(int $memoryInByte): string
    {
        return number_format(round($memoryInByte / 1048576, 4), 4, '.', '');
    }

    /**
     * Round and format the duration for end-user display string with fixed precision.
     *
     * @param float $duration Duration in seconds.
     * @return string Formatted duration (e.g. "0.123456").
     */
    public static function formatDuration(float $duration): string
    {
        return number_format(round($duration, 6), 6, '.', '');
    }


    /**
     * Convert a throwable into ExceptionItem
     *
     * @param \Throwable $exception
     * @return ExceptionItem
     */
    public static function getExceptionItem(\Throwable $exception): ExceptionItem
    {
        return new ExceptionItem($exception);
    }

    /**
     * Get a pretty exception message from a Throwable instance
     *
     * @param \Throwable $exception
     * @param ExceptionItem|null $exceptionItem Use ExceptionItem to get more options
     * @return string
     */
    public static function getExceptionMessage(\Throwable $exception, ?ExceptionItem &$exceptionItem = null): string
    {
        $exceptionItem = self::getExceptionItem($exception);
        $cliErrorHandler = new CliHandler();
        return $cliErrorHandler->getSmallErrorMessage($exceptionItem);
    }

    /**
     * Used to stringify arguments to show in a test
     *
     * @param mixed $args
     * @return string
     */
    public static function stringifyArgs(mixed $args): string
    {
        $levels = 0;
        $str = self::stringify($args, $levels);
        if ($levels > 1) {
            return "[$str]";
        }
        return $str;
    }

    /**
     * Stringify an array and objects
     *
     * @param mixed $arg
     * @param int $levels
     * @return string
     */
    public static function stringify(mixed $arg, int &$levels = 0): string
    {
        if (is_array($arg)) {
            $items = array_map(function ($item) use (&$levels) {
                $levels++;
                return self::stringify($item, $levels);
            }, $arg);
            return implode(', ', $items);
        }

        if (is_object($arg)) {
            return get_class($arg);
        }

        return (string)$arg;
    }

    /**
     * Create a file instead of eval for improved debug
     *
     * @param string $filename
     * @param string $input
     * @return void
     * @throws Exception
     */
    public static function createFile(string $filename, string $input): void
    {
        $temp = getenv('UNITARY_TEMP_DIR');
        $tempDir = $temp !== false ? $temp : sys_get_temp_dir();
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0777, true);
        }
        $tempFile = rtrim($tempDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
        file_put_contents($tempFile, "<?php\n" . $input);

        if (!is_file($tempFile)) {
            throw new Exception("Unable to create file $tempFile");
        }
        include $tempFile;

        /*
        register_shutdown_function(function () use ($tempFile) {
            unlink($tempFile);
        });
         */
    }

    /**
     * Processes a trace array to retrieve specific details about the file, line, and code context.
     *
     * @param array $trace The trace array containing details such as file and line.
     * @return array An associative array with keys 'line', 'file', and 'code' representing the line number, file path, and contextual code respectively.
     * @throws ErrorException
     */
    public static function getTrace(array $trace): array
    {
        $codeLine = [
            'line' => 0,
            'file' => '',
            'code' => 0
        ];
        $file = (string)($trace['file'] ?? '');
        if (is_file($file)) {
            $line = (int)($trace['line'] ?? 0);
            $lines = file($file);
            $code = "";
            if ($lines !== false) {
                $code = trim($lines[$line - 1] ?? '');
                if (str_starts_with($code, '->')) {
                    $code = substr($code, 2);
                }
                $code = self::excerpt($code);
            }

            $codeLine['line'] = $line;
            $codeLine['file'] = $file;
            $codeLine['code'] = $code;

        }

        return $codeLine;
    }

    /**
     * Create a checksum that is this array
     *
     * @param array $array
     * @return string
     * @throws \JsonException
     */
    public static function md5Array(array $array): string
    {
        $normalized = json_encode($array, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return md5($normalized);
    }

    /**
     * Generates an excerpt from the given string with a specified maximum length.
     *
     * @param string $value The input string to be excerpted.
     * @param int $length The maximum length of the excerpt. Defaults to 80.
     * @return string The resulting excerpted string.
     * @throws ErrorException
     */
    final public static function excerpt(string $value, int $length = 80): string
    {
        $format = new Str($value);
        return (string)$format->excerpt($length)->get();
    }

    /**
     * Used to get a readable value (Move to utility)
     *
     * @param mixed|null $value
     * @param bool $minify
     * @return string
     * @throws ErrorException
     */
    public static function stringifyDataTypes(mixed $value = null, bool $minify = false): string
    {
        if (is_bool($value)) {
            return '"' . ($value ? "true" : "false") . '"' . ($minify ? "" : " (type: bool)");
        }
        if (is_int($value)) {
            return '"' . self::excerpt((string)$value) . '"' . ($minify ? "" : " (type: int)");
        }
        if (is_float($value)) {
            return '"' . self::excerpt((string)$value) . '"' . ($minify ? "" : " (type: float)");
        }
        if (is_string($value)) {
            return '"' . self::excerpt($value) . '"' . ($minify ? "" : " (type: string)");
        }
        if (is_array($value)) {
            $json = json_encode($value);
            if ($json === false) {
                return "(unknown type)";
            }
            return '"' . self::excerpt($json) . '"' . ($minify ? "" : " (type: array)");
        }
        if (is_callable($value)) {
            return '"' . self::excerpt(get_class((object)$value)) . '"' . ($minify ? "" : " (type: callable)");
        }
        if (is_object($value)) {
            return '"' . self::excerpt(get_class($value)) . '"' . ($minify ? "" : " (type: object)");
        }
        if ($value === null) {
            return '"null"'. ($minify ? '' : ' (type: null)');
        }
        if (is_resource($value)) {
            return '"' . self::excerpt(get_resource_type($value)) . '"' . ($minify ? "" : " (type: resource)");
        }

        return "(unknown type)";
    }
}
