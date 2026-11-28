<?php

namespace MaplePHP\Unitary\Renders;

use AssertionError;
use MaplePHP\Blunder\ExceptionItem;
use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Handlers\CliHandler;
use Psr\Http\Message\StreamInterface;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\Interfaces\BodyInterface;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\TestCase;
use MaplePHP\Unitary\TestItem;
use MaplePHP\Unitary\TestUnit;
use ReflectionProperty;
use RuntimeException;

class AbstractRenderHandler implements BodyInterface
{
    protected TestCase $case;
    protected string $suitName = "";
    protected string $checksum = "";
    protected bool $show = false;
    protected bool $verbose = false;
    protected bool $alwaysShowFiles = false;
    protected array $tests = [];
    protected string $outputBuffer = "";

    protected StreamInterface $body;

    public function __construct(?StreamInterface $body = null)
    {
        $this->case = new TestCase();
        $this->body = $body ?? new Stream(Stream::TEMP);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setVerbose(bool $verbose): void
    {
        $this->verbose = $verbose;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setAlwaysShowFiles(bool $alwaysShowFiles): void
    {
        $this->alwaysShowFiles = $alwaysShowFiles;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setCase(TestCase $testCase): void
    {
        $this->case = $testCase;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setSuitName(string $title): void
    {
        $this->suitName = $title;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setChecksum(string $checksum): void
    {
        $this->checksum = $checksum;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setTests(array $tests): void
    {
        $this->tests = $tests;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function setShow(bool $show): void
    {
        $this->show = $show;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function outputBuffer(string $addToOutput = ''): string
    {
        $this->outputBuffer = $addToOutput;
        return $this->outputBuffer;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function buildBody(): void
    {
        throw new RuntimeException('Your handler is missing the execution method.');
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function buildNotes(): void
    {

        throw new RuntimeException('Your handler is missing the execution method.');
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function getBody(): StreamInterface
    {
        // Older renderers can define a constructor without calling the parent constructor.
        if (!(new ReflectionProperty(self::class, 'body'))->isInitialized($this)) {
            $this->body = new Stream(Stream::TEMP);
        }
        return $this->body;
    }

    /**
     * Get error type
     *
     * @param TestUnit $test
     * @return string
     */
    public function getType(TestUnit $test): string
    {
        $throwable = $this->getThrowable($test);
        return $throwable !== null ? get_class($throwable->getException()) : "Validation error";
    }

    /**
     * @param TestUnit|null $test
     * @return bool
     */
    public function isAssert(?TestUnit $test = null): bool
    {
        return $test === null ? $this->case->isAssert() : $test->isHardStop();
    }

    /**
     * Get a expected case name/message
     *
     * @param TestUnit $test
     * @return string
     */
    public function getCaseName(TestUnit $test): string
    {
        $msg = $test->getMessage() ?? "";
        if($msg !== "") {
            return $msg;
        }
        return $test->isValid() ? "All validations passed" : "One or more validations failed";
    }

    /**
     * Get expected error type
     *
     * @param TestUnit $test
     * @return string
     */
    public function getErrorType(TestUnit $test): string
    {
        if($test->isValid()) {
            return "";
        }

        if ($test->hasError()) {
            return "error";
        }
        if ($this->isAssert($test)) {
            return "Assertion failure";
        }
        return "failure";
    }

    /**
     * Get the throwable attached to this result
     * @param TestUnit $test
     * @return ExceptionItem|null
     */
    public function getThrowable(TestUnit $test): ?ExceptionItem
    {
        return $test->getThrowable();
    }

    /**
     * Check if Error is a PHP error, if false and has error then the error is an unhandled exception error.
     *
     * @param TestUnit $test
     * @return bool
     */
    public function isPHPError(TestUnit $test): bool
    {
        $throwable = $this->getThrowable($test);
        return ($throwable !== null && $throwable->getException() instanceof BlunderErrorException);
    }

    /**
     * Returns true if an assert error as been triggered
     *
     * @return bool
     */
    public function hasAssertError(): bool
    {
        return $this->case->getThrowable() !== null && $this->case->getThrowable()->getException() instanceof AssertionError;
    }

    /**
     * Returns assert message if an assert error has been triggered
     *
     * @return string
     */
    public function getAssertMessage(): string
    {
        $throwable = $this->case->getThrowable();
        return $throwable !== null && $this->hasAssertError() ? $throwable->getException()->getMessage() : "";
    }

    /**
     * Get class name
     *
     * @return string
     */
    protected function getClassName(): string
    {
        return str_replace(['_', '-'], '.', basename($this->suitName, ".php"));
    }

    /**
     * Get error message
     *
     * @param TestUnit $test
     * @return string
     */
    public function getErrorMessage(TestUnit $test): string
    {
        $throwable = $this->getThrowable($test);
        if($throwable === null) {
            return "";
        }
        $cliErrorHandler = new CliHandler();
        return $cliErrorHandler->getErrorMessage($throwable);
    }

    /**
     * Get error message
     *
     * @param TestUnit $test
     * @return string
     */
    public function getSmallErrorMessage(TestUnit $test): string
    {
        $throwable = $this->getThrowable($test);
        if($throwable === null) {
            return "";
        }
        $cliErrorHandler = new CliHandler();
        return $cliErrorHandler->getSmallErrorMessage($throwable);
    }

    /**
     * Get message, will return an autogenerated message of validation errors
     *
     * @param TestUnit $test
     * @param TestItem $unit
     * @return string
     */
    public function getMessage(TestUnit $test, TestItem $unit): string
    {
        $validation = $unit->getValidationTitle();
        return $this->padString($test, $validation) . " → failed";
    }

    /**
     * Will pad validation method string
     *
     * @param TestUnit $test
     * @param string $description
     * @return string
     */
    public function padString(TestUnit $test, string $description): string
    {
        $lengthA = $test->getValidationLength();
        return "   " . str_pad($description, $lengthA);
    }

    /**
     * The default string pad left
     *
     * @param TestUnit $test
     * @param string $text
     * @return string
     */
    public function setPad(TestUnit $test, string $text) {
        $length = $test->getValidationLength();
        return "   " . str_pad($text, $length);
    }

    /**
     * @param TestItem $unit
     * @param string $failedMsg
     * @return string
     * @throws \ErrorException
     */
    public function getComparison(TestItem $unit, string $failedMsg): string
    {
        if ($unit->hasComparison()) {
            $compare = $unit->getComparison();
            $lengthB = (strlen($compare) + strlen($failedMsg) - 8);
            return  str_pad($compare, $lengthB, " ", STR_PAD_LEFT);
        }

        return "";
    }

    /**
     * Get input value as string
     *
     * Note: Will stringify every value into something more readable
     *
     * @param TestUnit $test
     * @return string
     * @throws \ErrorException
     */
    public function getValue(TestUnit $test): string
    {
        return Helpers::stringifyDataTypes($test->getValue());
    }

    /**
     * Make a file path into a title
     *
     * @param string $file
     * @param int $length
     * @param bool $removeSuffix
     * @return string
     */
    protected function formatFileTitle(string $file, int $length = 3, bool $removeSuffix = true): string
    {
        $file = explode("/", $file);
        if ($removeSuffix) {
            //$pop = array_pop($file);
            //$file[] = substr($pop, (int)strpos($pop, 'unitary') + 8);
        }
        $file = array_chunk(array_reverse($file), $length);
        $file = implode("\\", array_reverse($file[0]));
        //$exp = explode('.', $file);
        //$file = reset($exp);
        return ".." . $file;
    }
}
