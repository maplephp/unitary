<?php

declare(strict_types=1);

namespace MaplePHP\Unitary\Tests;

use Closure;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

final class CliFixture
{
    public static function plainText(string $output): string
    {
        return preg_replace('/\x1b\[[0-9;]*m/', '', $output);
    }

    /** @return array{int, int, int, int}|null Tests, failures, errors and skipped groups. */
    public static function summary(string $output): ?array
    {
        $pattern = '/^Tests: (\d+) [.•] Failures: (\d+) [.•] Errors: (\d+) [.•] Skipped: (\d+)\h*\r?$/mu';
        if (!preg_match($pattern, self::plainText($output), $matches)) {
            return null;
        }
        return [(int)$matches[1], (int)$matches[2], (int)$matches[3], (int)$matches[4]];
    }

    public static function withFiles(array $fixtures, Closure $test): void
    {
        $directory = tempnam(sys_get_temp_dir(), 'maple-unitary-');
        if ($directory === false || !unlink($directory) || !mkdir($directory)) {
            throw new RuntimeException('Could not create test fixture directory.');
        }
        try {
            foreach ($fixtures as $filename => $source) {
                $path = "$directory/$filename";
                $parent = dirname($path);
                if (!is_dir($parent)) {
                    mkdir($parent, 0777, true);
                }
                file_put_contents($path, (str_ends_with($filename, '.php') ? "<?php\n" : '') . $source);
            }
            $test($directory);
        } finally {
            $entries = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($entries as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
    }

    public static function runPhp(string $directory, array $arguments, ?string $stdoutFile = null): array
    {
        $stdout = $stdoutFile === null ? ['pipe', 'w'] : ['file', $stdoutFile, 'w'];
        $process = proc_open([PHP_BINARY, ...$arguments], [1 => $stdout, 2 => ['pipe', 'w']], $pipes, $directory);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start PHP fixture.');
        }
        if ($stdoutFile === null) {
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
        }
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        return [$exit, $stdoutFile === null ? $stdout : file_get_contents($stdoutFile), $stderr];
    }
}
