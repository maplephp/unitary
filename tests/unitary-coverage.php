<?php

use MaplePHP\Unitary\Console\Enum\CoverageIssue;
use MaplePHP\Unitary\Support\TestUtils\CodeCoverage;
use MaplePHP\Unitary\TestCase;
use MaplePHP\Unitary\Tests\CliFixture;

require_once __DIR__ . '/TestLib/CliFixture.php';

group('Coverage respects source boundaries and collector ownership', static function (TestCase $case) {
    CliFixture::withFiles([
        'src/Number.php' => 'return static function (bool $positive) {
            if ($positive) {
                return 1;
            }
            return -1;
        };',
        'src-extra/Other.php' => 'return 2;',
        'src/tests/Example.php' => 'return 3;',
    ], static function (string $directory) use ($case) {
        $directory = realpath($directory);
        $source = "$directory/src/Number.php";
        $collector = new CodeCoverage($directory);
        $case->expect($collector->end(...))->isThrowable(BadMethodCallException::class)->validate();
        $case->expect($collector->getResponse(...))->isThrowable(BadMethodCallException::class)->validate();
        $case->expect(fn () => $collector->start("$directory/absent"))->isThrowable(InvalidArgumentException::class)->validate();
        $case->expect($collector->sourceDirectoryForTests($source))->isEqualTo($directory)->validate();
        $case->expect($collector->sourceDirectoryForTests("$directory/src/tests"))->isEqualTo($directory)->validate();
        $case->expect($collector->sourceDirectoryForTests("$directory/src"))->isEqualTo("$directory/src")->validate();

        $collector->start("$directory/src");
        if ($collector->hasIssue()) {
            $expected = !function_exists('xdebug_info') ? CoverageIssue::MissingXdebug :
                ($collector->hasXdebugCoverage() ? CoverageIssue::AlreadyRunning : CoverageIssue::MissingCoverage);
            $case->expect($collector->getIssue() === $expected)->isTrue()->validate();
            $collector->end();
            $case->expect($collector->getResponse())->isFalse()->validate();
            if ($expected === CoverageIssue::AlreadyRunning) {
                $case->expect(xdebug_code_coverage_started())->isTrue()->validate();
            }
            return;
        }
        try {
            $case->expect($collector->start(...))->isThrowable(BadMethodCallException::class)->validate();
            $case->expect($collector->getResponse(...))->isThrowable(BadMethodCallException::class)->validate();
            $nested = new CodeCoverage($directory);
            $nested->start();
            $nested->end();
            $case->expect($nested->getIssue() === CoverageIssue::AlreadyRunning)->isTrue()->validate();
            $case->expect(xdebug_code_coverage_started())->isTrue()->validate();
            (require $source)(true);
            require "$directory/src-extra/Other.php";
            require "$directory/src/tests/Example.php";
        } finally {
            $collector->end();
        }
        $lines = array_count_values($collector->getRawData()[$source]);
        $expectedTotal = $lines[1] + $lines[-1];
        $case->expect($collector->getResponse())->isEqualTo([
            'totalLines' => $expectedTotal,
            'executedLines' => $lines[1],
            'percent' => round(100 * $lines[1] / $expectedTotal, 2),
        ])->validate();
        $collector->exclude([], true);
        $case->expect($collector->getResponse()['totalLines'] > $expectedTotal)->isTrue()->validate();
        $collector->start($source);
        (require $source)(false);
        $collector->end();
        $case->expect($collector->getResponse()['executedLines'] > 0)->isTrue()->validate();
    });
});

group('Coverage recognizes the project’s Composer dependency directory', static function (TestCase $case) {
    CliFixture::withFiles(['packages/deps/vendor-name/package/Source.php' => 'return 1;'], static function ($root) use ($case) {
        $root = realpath($root);
        $vendor = "$root/packages/deps";
        $loader = new Composer\Autoload\ClassLoader($vendor);
        $loader->register();
        try {
            $coverage = new CodeCoverage($root);
            $case->expect($coverage->sourceDirectoryForTests("$vendor/vendor-name/package"))->isEqualTo($root)->validate();
            $coverage->exclude([], true);
            $case->expect($coverage->sourceDirectoryForTests($vendor))->isEqualTo($vendor)->validate();
        } finally {
            $loader->unregister();
        }
    });
});
