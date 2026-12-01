<?php

namespace MaplePHP\Unitary\Console\Controllers;

use MaplePHP\Blunder\Exceptions\BlunderErrorException;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Blunder\Run;
use MaplePHP\DTO\Format\Clock;
use MaplePHP\Unitary\Console\ConsoleBindings;
use MaplePHP\Unitary\Renders\CliRenderer;
use MaplePHP\Unitary\Console\Services\RunTestService;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\Unit;
use Psr\Http\Message\ResponseInterface;
use MaplePHP\Unitary\Renders\JUnitRenderer;

/** @api Default test controller with hooks for custom console output. */
class RunTestController extends DefaultController
{

    /**
     * Main test runner
     */
    public function index(RunTestService $service): ResponseInterface
    {
        $type = ConsoleBindings::stringProp($this->props, 'type');
        switch ($type)
        {
            case "junit": case "xml":
                return $this->runJUnit($service);
            default:
                if(!($type === null || $type === "cli" || $type === "default")) {
                    throw new BlunderSoftException(
                        "Unsupported argument type value: \"{$type}\". See the help documentation for details."
                    );
                }
                return $this->runCli($service);
        }
    }

    /**
     * Main test runner
     */
    protected function runCli(RunTestService $service): ResponseInterface
    {
        $handler = new CliRenderer($this->command);
        $response = $service->run($handler);
        $this->buildFooter();
        return $response;
    }

    /**
     * Run tests and serialize the results as JUnit XML. In CLI, send captured test output to STDERR.
     *
     * @param RunTestService $service Service that discovers and executes tests with the JUnit renderer.
     * @return ResponseInterface Command response with the serialized XML in its body.
     * @throws BlunderSoftException If the XMLWriter extension is unavailable.
     * @throws \RuntimeException If the serialized XML cannot be written to the response body.
     */
    protected function runJUnit(RunTestService $service): ResponseInterface
    {
        if (!class_exists(\XMLWriter::class)) {
            throw new BlunderSoftException('JUnit output requires the XMLWriter extension.');
        }
        $suites = new \XMLWriter();
        $suites->openMemory();
        $suites->setIndent(true);
        $suites->setIndentString("    ");
        $handler = new JUnitRenderer($suites);

        // Test files can produce output while being loaded, before a group starts.
        $bufferLevel = ob_get_level();
        $output = '';
        ob_start();
        // Blunder 1.3 clears output buffers when converting a PHP warning to an exception.
        $needsLegacyWarningHandler = !method_exists(Run::class, 'register');
        if ($needsLegacyWarningHandler) {
            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
                if ((error_reporting() & $severity) === 0) {
                    return false;
                }
                throw new BlunderErrorException($message, 0, $severity, $file, $line);
            }, E_WARNING | E_USER_ERROR | E_RECOVERABLE_ERROR);
        }
        try {
            $response = $service->run($handler);
        } finally {
            if ($needsLegacyWarningHandler) {
                restore_error_handler();
            }
            while (ob_get_level() > $bufferLevel) {
                $flags = ob_get_status()['flags'] ?? 0;
                if (!is_int($flags) || ($flags & PHP_OUTPUT_HANDLER_REMOVABLE) === 0) {
                    break;
                }
                $output = (string)ob_get_clean() . $output;
            }
            if ($output !== '') {
                $handler->outputBuffer($output);
                $handler->buildNotes();
            }
        }

        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString("    ");
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('testsuites');
        $handler->writeTotals($xml);
        $xml->writeRaw($suites->outputMemory());
        $xml->endElement();
        $xml->endDocument();

        $response->getBody()->write($xml->outputMemory());
        return $response;
    }

    /**
     * Create a footer showing and end of script command
     *
     * This is not really part of the Unit test library, as other stuff might be present here
     *
     * @return void
     * @throws \Exception
     */
    protected function buildFooter(): void
    {
        $dot = $this->command->getAnsi()->middot();
        $this->command->message($this->command->getAnsi()->line(80));
        $this->command->message(
            $this->command->getAnsi()->style(
                ["bold", Unit::isSuccessful() ? "green" : "red"],
                "\nTests: " . Unit::getTotalTests() . " $dot " .
                "Failures: " . Unit::getTotalFailed() . " $dot " .
                "Errors: " . Unit::getTotalErrors() . " $dot " .
                "Skipped: " . Unit::getTotalSkipped() . " \n"
            )
        );
        $this->command->message(
            $this->command->getAnsi()->style(
                ["italic", "grey"],
                "Duration: " . Helpers::formatDuration(Unit::getTotalDuration()) . " seconds $dot " .
                "Memory: " . Helpers::byteToMegabyte((int)Unit::getTotalMemory()) . " MB $dot " .
                "Date: " . Clock::value("now")->iso() . "\n"
            )
        );
        $this->command->message($this->command->getAnsi()->line(80));
        $this->command->message("");
    }
}
