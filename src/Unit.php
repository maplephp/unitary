<?php

/**
 * Unit — Part of the MaplePHP Unitary Testing Library
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */

declare(strict_types=1);

namespace MaplePHP\Unitary;

use Closure;
use ErrorException;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use Psr\Http\Message\StreamInterface;
use MaplePHP\Prompts\Command;
use MaplePHP\Unitary\Config\TestConfig;
use MaplePHP\Unitary\Renders\CliRenderer;
use MaplePHP\Unitary\Renders\JUnitRenderer;
use MaplePHP\Unitary\Interfaces\BodyInterface;
use RuntimeException;
use Throwable;

final class Unit
{
    private BodyInterface $handler;
    private int $index = 0;
    /** @var array<int, TestCase> */
    private array $cases = [];
    private ?int $fileErrorIndex = null;
    private bool $disableAllTests = false;
    private bool $executed = false;
    private string $file = "";
    private bool $showErrorsOnly = false;
    private bool $failFast = false;
    private ?string $show = null;
    private bool $verbose = false;
    private bool $alwaysShowFiles = false;
    private const EMPTY_TOTALS = [
        'passed' => 0,
        'tests' => 0,
        'failures' => 0,
        'errors' => 0,
        'skipped' => 0,
        'memory' => 0.0,
        'duration' => 0.0,
    ];
    /** @var array{passed: int, tests: int, failures: int, errors: int, skipped: int, memory: float, duration: float} */
    private static array $totals = self::EMPTY_TOTALS;
    private static array $runStack = [];

    /**
     * Initialize Unit test instance with optional handler
     *
     * @param BodyInterface|null $handler Optional handler for test execution
     */
    public function __construct(BodyInterface|null $handler = null)
    {
        $this->setHandler($handler);
    }

    /**
     * Get the PSR stream from the handler
     *
     * @return StreamInterface
     */
    public function getBody(): StreamInterface
    {
        return $this->handler->getBody();
    }

    /**
     * Set output handler
     *
     * @param BodyInterface|null $handler
     * @return $this
     */
    public function setHandler(BodyInterface|null $handler = null): self
    {
        $this->handler = ($handler === null) ? new CliRenderer(new Command()) : $handler;
        return $this;
    }

    /**
     * Will pass a test file name to script used to:
     * - Allocate tests
     * - Show where tests is executed
     *
     * @param string $file
     * @return $this
     */
    public function setFile(string $file): Unit
    {
        $this->file = $file;
        return $this;
    }

    /**
     * Will exit script if errors is thrown
     *
     * @param bool $failFast
     * @return $this
     */
    public function setFailFast(bool $failFast): Unit
    {
        $this->failFast = $failFast;
        return $this;
    }

    /**
     * Will only display error and hide passed tests
     *
     * @param bool $showErrorsOnly
     * @return $this
     */
    public function setShowErrorsOnly(bool $showErrorsOnly): Unit
    {
        $this->showErrorsOnly = $showErrorsOnly;
        return $this;
    }

    /**
     * Display only one test -
     * Will accept either file checksum or name form named tests
     *
     * @param string|null $show
     * @return $this
     */
    public function setShow(?string $show = null): Unit
    {
        $this->show = $show;
        return $this;
    }

    /**
     * Show hidden messages
     *
     * @param bool $verbose
     * @return void
     */
    public function setVerbose(bool $verbose): void
    {
        $this->verbose = $verbose;
    }

    /**
     * Show file paths even on passed tests
     *
     * @param bool $alwaysShowFiles
     * @return void
     */
    public function setAlwaysShowFiles(bool $alwaysShowFiles): void
    {
        $this->alwaysShowFiles = $alwaysShowFiles;
    }

    /**
     * This will pass over all relevant configurations to new Unit instances
     *
     * @param Unit $inst
     * @return $this
     */
    public function inheritConfigs(Unit $inst): Unit
    {
        $this->handler = $inst->handler;
        $this->file = $inst->file;
        $this->showErrorsOnly = $inst->showErrorsOnly;
        $this->failFast = $inst->failFast;
        $this->show = $inst->show;
        $this->verbose = $inst->verbose;
        $this->alwaysShowFiles = $inst->alwaysShowFiles;
        return $this;
    }

    /**
     * Check if all executed tests is successful
     *
     * @return bool
     */
    public static function isSuccessful(): bool
    {
        return self::$totals['failures'] === 0 && self::$totals['errors'] === 0;
    }

    /** @internal Start a run shared by all files in one discovery call. */
    public static function beginRun(): void
    {
        self::$runStack[] = self::$runStack === [] ? null : self::$totals;
        self::$totals = self::EMPTY_TOTALS;
    }

    /** @internal Keep completed top-level totals available and resume an enclosing run. */
    public static function endRun(): void
    {
        $previous = array_pop(self::$runStack);
        if ($previous !== null) {
            self::$totals = $previous;
        }
    }

    /**
     * Get number of executed passed tests
     *
     * @return int
     */
    public static function getPassedTests(): int
    {
        return self::$totals['passed'];
    }

    /**
     * Get number of executed tests
     *
     * @return int
     */
    public static function getTotalTests(): int
    {
        return self::$totals['tests'];
    }

    /**
     * Get the total number of failed tests
     *
     * @return int
     */
    public static function getTotalFailed(): int
    {
        return self::$totals['failures'];
    }

    /**
     * Get the total number of error
     *
     * NOTE: That an error is a PHP failure or a exception that has been thrown.
     *
     * @return int
     */
    public static function getTotalErrors(): int
    {
        return self::$totals['errors'];
    }

    /**
     * Get the total number of skipped grouped test
     *
     * @return int
     */
    public static function getTotalSkipped(): int
    {
        return self::$totals['skipped'];
    }

    /**
     * Increment error count
     *
     * @return void
     */
    public static function incrementErrors(): void
    {
        self::$totals['errors']++;
    }

    /**
     * Get total duration of all tests
     *
     * @return float
     */
    public static function getTotalDuration(): float
    {
        return self::$totals['duration'];
    }

    /**
     * Get total duration of all tests
     *
     * @return float
     */
    public static function getTotalMemory(): float
    {
        return self::$totals['memory'];
    }

    /**
     * This will disable "ALL" tests in the test file
     * If you want to skip a specific test, use the TestConfig class instead
     *
     * @param bool $disable
     * @return void
     */
    public function disableAllTest(bool $disable): void
    {
        $this->disableAllTests = $disable;
    }

    public function isDisabled(): bool
    {
        return $this->disableAllTests;
    }

    /**
     * Name has been changed to case
     *
     * Note: This will become DEPRECATED in the future with exception
     *
     * @param string $message
     * @param Closure $callback
     * @return void
     */
    public function add(string $message, Closure $callback): void
    {
        $this->case($message, $callback);
    }

    /**
     * Adds a test case to the collection (group() is preferred over case())
     * The key difference from group() is that this TestCase will NOT be bound the Closure
     *
     * @param string|TestConfig $message The message or configuration for the test case.
     * @param Closure $expect The closure containing the test case logic.
     * @param TestConfig|null $config
     * @return void
     */
    public function group(string|TestConfig $message, Closure $expect, ?TestConfig $config = null): void
    {
        if ($config !== null) {
            $subject = $message instanceof TestConfig ? (string)$message->message : $message;
            $message = $config->hasSubject() ? $config : $config->withSubject($subject);
        }
        $this->addCase($message, $expect);
    }

    /**
     * Adds a test case to the collection.
     * The key difference from group() is that this TestCase will be bound the Closure
     * Not Deprecated but might be in the far future
     *
     * @param string|TestConfig $message The message or configuration for the test case.
     * @param Closure $callback The closure containing the test case logic.
     * @return void
     */
    public function case(string|TestConfig $message, Closure $callback): void
    {
        $this->addCase($message, $callback, true);
    }

    /**
     * Execute tests suite
     *
     * @return bool
     * @throws ErrorException
     * @throws BlunderErrorException
     * @throws Throwable
     */
    public function execute(): bool
    {
        if ($this->executed || $this->disableAllTests || $this->cases === []) {
            return false;
        }
        $handler = $this->handler;
        $fileChecksum = md5($this->file);
        $bufferLevel = ob_get_level();
        ob_start();
        try {
            foreach ($this->cases as $index => $row) {
                $checksum = $fileChecksum . $index;
                $show = $this->show !== null && ($row->getConfig()->select === $this->show || $this->show === $checksum);
                if ($this->show !== null && !$show && $index !== $this->fileErrorIndex) {
                    continue;
                }

                $interruption = null;
                try {
                    $row->setFailFast($this->failFast && !$row->getConfig()->skip)->dispatchTest($row);
                    $results = $row->runDeferredValidations();
                } catch (Throwable $exception) {
                    if (!$this->failFast || !($handler instanceof JUnitRenderer)) {
                        throw $exception;
                    }
                    $results = $row->getResults();
                    $interruption = $exception;
                }
                $this->countResults($row);

                if ($interruption === null && $this->showErrorsOnly && !$row->hasFailed() && !($show && $row->getConfig()->skip)) {
                    continue;
                }
                $handler->setCase($row);
                $handler->setSuitName($this->file);
                $handler->setChecksum($checksum);
                $handler->setTests($results);
                $handler->setShow($show);
                $handler->setVerbose($this->verbose);
                $handler->setAlwaysShowFiles($this->alwaysShowFiles);
                $handler->buildBody();
                if ($interruption !== null) {
                    throw $interruption;
                }
            }
            $output = $this->closeBuffersAbove($bufferLevel);
        } finally {
            $this->closeBuffersAbove($bufferLevel);
        }
        // Legacy renderers may close a buffer while accepting the captured output.
        $rendererBufferLevel = ob_get_level();
        ob_start();
        try {
            $output = $handler->outputBuffer($output);
        } finally {
            $this->closeBuffersAbove($rendererBufferLevel);
        }
        if ($output !== '') {
            $handler->buildNotes();
        }
        $this->executed = true;
        return true;
    }

    private function closeBuffersAbove(int $level): string
    {
        $contents = '';
        while (ob_get_level() > $level) {
            $flags = ob_get_status()['flags'] ?? null;
            if (!is_int($flags) || ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                break;
            }
            $contents = (string)ob_get_clean() . $contents;
        }
        return $contents;
    }

    private function countResults(TestCase $case): void
    {
        $skipped = $case->getConfig()->skip;
        self::$totals['tests'] += $case->getTotal();
        self::$totals['passed'] += $skipped ? $case->getTotal() : $case->getCount();
        self::$totals['failures'] += $skipped ? 0 : $case->getFailedCount();
        self::$totals['errors'] += $skipped ? 0 : $case->getErrors();
        self::$totals['skipped'] += $case->getSkipped();
        self::$totals['memory'] += $case->getMemory();
        self::$totals['duration'] += $case->getDuration();
    }

    /** @internal Report a file-load error even when --show selects another group. */
    public function addFileError(Throwable $exception): void
    {
        $this->fileErrorIndex = $this->index;
        $this->group('PHP error', static function () use ($exception) {
            throw $exception;
        });
    }

    /**
     * Validate method that must be called within a group method
     *
     * @return self
     * @throws RuntimeException When called outside a group method
     */
    public function validate(): self
    {
        throw new RuntimeException("The validate() method must be called inside a group() method! " .
            "Move this validate() call inside your group() callback function.");
    }

    /**
     * Validate method that must be called within a group method
     *
     * @return self
     * @throws RuntimeException When called outside a group method
     */
    public function assert(): self
    {
        throw new RuntimeException("The assert() method must be called inside a group() method! " .
            "Move this assert() call inside your group() callback function.");
    }

    /**
     * Adds a test case to the collection.
     *
     * @param string|TestConfig $message The description or configuration of the test case.
     * @param Closure $expect The closure that defines the test case logic.
     * @param bool $bindToClosure Indicates whether the closure should be bound to TestCase.
     * @return void
     */
    protected function addCase(string|TestConfig $message, Closure $expect, bool $bindToClosure = false): void
    {
        $testCase = new TestCase($message);
        $testCase->setFailFast($this->failFast);
        $testCase->bind($expect, $bindToClosure);
        $this->cases[$this->index] = $testCase;
        $this->index++;
    }

    // Deprecated: Almost same as `disableAllTest`, for older versions
    public function skip(bool $disable): self
    {
        $this->disableAllTests = $disable;
        return $this;
    }

    /**
     * DEPRECATED: Use TestConfig::setSelect instead
     * See documentation for more information
     *
     * @return void
     */
    public function manual(): void
    {
        throw new RuntimeException("Manual method has been deprecated, use TestConfig::setSelect instead. " .
            "See documentation for more information.");
    }

    /**
     * DEPRECATED: Not used anymore
     *
     * @return $this
     */
    public function addTitle(): self
    {
        return $this;
    }
}
