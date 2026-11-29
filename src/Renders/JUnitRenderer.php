<?php

namespace MaplePHP\Unitary\Renders;

use MaplePHP\DTO\Format\Clock;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\TestItem;
use MaplePHP\Unitary\TestUnit;
use RuntimeException;
use Throwable;
use XMLWriter;

/**
 * @api
 * @psalm-type ReportCounts = array{tests: int, failures: int, errors: int, skipped: int}
 */
class JUnitRenderer extends AbstractRenderHandler
{
    private const EMPTY_COUNTS = ['tests' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0];
    private const COUNT_BY_STATUS = ['failure' => 'failures', 'error' => 'errors', 'skipped' => 'skipped'];

    private XMLWriter $xml;
    /** @var ReportCounts */
    private array $counts = self::EMPTY_COUNTS;
    private float $duration = 0;
    private ?Throwable $lastReportedException = null;

    /**
     * Use the writer for the suites that make up the report.
     */
    public function __construct(XMLWriter $xml)
    {
        parent::__construct();
        $this->xml = $xml;
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function buildBody(): void
    {
        $config = $this->case->getConfig();
        $name = $config->select !== '' ? $config->select : (string)$this->case->getMessage();
        $tests = $this->tests;
        if ($config->skip && $tests === []) {
            $tests[] = new TestUnit($name);
        }

        $results = [];
        $counts = self::EMPTY_COUNTS;
        foreach ($tests as $test) {
            if (!$test instanceof TestUnit) {
                throw new RuntimeException('The suite must contain instances of ' . TestUnit::class . '.');
            }
            $status = $this->getStatus($test, $config->skip);
            // Prepare diagnostics before writing the suite so they cannot leave a partial report.
            $failure = $status === 'failure' && $test->getThrowable() === null
                ? $this->formatValidationFailure($test)
                : null;
            $results[] = [$test, $status, $failure];
            $counts['tests']++;
            if ($status !== '') {
                $counts[self::COUNT_BY_STATUS[$status]]++;
            }
        }

        $duration = $this->case->getDuration();
        $className = $this->getClassName();
        $this->startSuite($name, $counts, $duration);
        $this->writeAttribute('id', $this->checksum);
        if ($this->show || $this->alwaysShowFiles || $this->verbose) {
            $this->writeAttribute('file', $this->suitName);
        }

        foreach ($results as [$test, $status, $failure]) {
            $this->startTestcase($className, $this->getCaseName($test));
            if ($status === 'skipped') {
                $this->xml->writeElement('skipped');
            } elseif ($status !== '') {
                $type = $this->getType($test);
                if ($failure !== null) {
                    [$message, $details] = $failure;
                    $this->xml->startElement('failure');
                    $this->writeAttribute('type', $type);
                    $this->writeAttribute('message', $message);
                    $this->xml->text($this->xmlText($details));
                } else {
                    $this->buildErrors($test, $status, $type);
                }
                $this->xml->endElement();
            }
            $this->xml->endElement();
        }

        $this->xml->endElement();
    }

    /** @internal Serialize a failure that prevented discovery or execution from completing. */
    public function buildRunError(Throwable $exception): void
    {
        if ($exception === $this->lastReportedException) {
            return;
        }
        $this->startSuite('Unitary run', ['tests' => 1, 'failures' => 0, 'errors' => 1, 'skipped' => 0], 0);
        $this->startTestcase('Unitary', 'Run aborted');
        $this->writeException($exception, 'error', get_class($exception));
        $this->xml->endElement();
        $this->xml->endElement();
        $this->xml->endElement();
    }

    /** @internal Add the report totals to the outer <testsuites> element. */
    public function writeTotals(XMLWriter $xml): void
    {
        $this->writeCounts($xml, $this->counts, $this->duration);
    }

    /**
     * {@inheritDoc}
     */
    #[\Override]
    public function buildNotes(): void
    {
        if (PHP_SAPI === 'cli' && $this->outputBuffer !== '') {
            fwrite(STDERR, $this->outputBuffer . PHP_EOL);
        }
    }

    /** @return ''|'failure'|'error'|'skipped' */
    private function getStatus(TestUnit $test, bool $skip): string
    {
        if ($skip) {
            return 'skipped';
        }
        if ($test->isValid()) {
            return '';
        }
        return $test->hasError() ? 'error' : 'failure';
    }

    /** @param ReportCounts $counts */
    private function startSuite(string $name, array $counts, float $duration): void
    {
        $timestamp = Clock::value('now')->iso();
        $this->xml->startElement('testsuite');
        $this->writeAttribute('name', $name);
        $this->writeCounts($this->xml, $counts, $duration);
        $this->writeAttribute('timestamp', $timestamp);
        foreach ($counts as $key => $count) {
            $this->counts[$key] += $count;
        }
        $this->duration += $duration;
    }

    /** @param ReportCounts $counts */
    private function writeCounts(XMLWriter $xml, array $counts, float $duration): void
    {
        foreach ($counts as $key => $count) {
            $xml->writeAttribute($key, (string)$count);
        }
        $xml->writeAttribute('time', Helpers::formatDuration($duration));
    }

    private function startTestcase(string $className, string $name): void
    {
        $this->xml->startElement('testcase');
        $this->writeAttribute('classname', $className);
        $this->writeAttribute('name', $name);
        // The runner measures the group as a whole.
        $this->xml->writeAttribute('time', '0.000000');
    }

    protected function buildErrors(TestUnit $test, string $errorType, string $type): void
    {
        $exception = $test->getThrowable()?->getException();
        if ($exception !== null) {
            $this->writeException($exception, $errorType, $type);
        }
    }

    private function writeException(Throwable $exception, string $status, string $type): void
    {
        $this->lastReportedException = $exception;
        $this->xml->startElement($status);
        $this->writeAttribute('type', $type);
        $message = $exception->getMessage();
        $this->writeAttribute('message', $message);
        $this->xml->text($this->xmlText(
            $message . "\n" . $exception->getFile() . ':' . $exception->getLine()
            . "\n" . $exception->getTraceAsString()
        ));
    }

    /** @return array{string, string} Failure message and details. */
    private function formatValidationFailure(TestUnit $test): array
    {
        $rules = [];
        foreach ($test->getUnits() as $rule) {
            /** @var TestItem $rule */
            if (!$rule->isValid()) {
                $ruleMessage = $rule->getValidationTitle();
                if ($rule->hasComparison()) {
                    $ruleMessage .= ': ' . $rule->getComparison();
                }
                $rules[] = $ruleMessage;
            }
        }
        $message = (string)$test->getMessage();
        if ($message === '') {
            $message = $rules[0] ?? 'Validation failed';
        }

        $trace = $test->getCodeLine();
        $details = $message . "\n";
        if ($trace['file'] !== '') {
            $details .= "Failed on {$trace['file']}:{$trace['line']}\n";
            if ($trace['code'] !== '') {
                $details .= " → {$trace['code']}\n";
            }
        }
        if ($rules !== []) {
            $details .= implode("\n", $rules) . "\n";
        }
        if ($test->hasValue()) {
            $details .= 'Input value: ' . $this->getValue($test) . "\n";
        }

        return [$message, $details];
    }

    private function writeAttribute(string $attribute, string $value): void
    {
        $this->xml->writeAttribute($attribute, $this->xmlText($value));
    }

    private function xmlText(string $value): string
    {
        // Replace malformed UTF-8 and forbidden XML 1.0 characters before XMLWriter escapes the text.
        $flags = ENT_XML1 | ENT_QUOTES;
        return htmlspecialchars_decode(htmlspecialchars($value, $flags | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8'), $flags);
    }
}
