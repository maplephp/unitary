<?php

namespace MaplePHP\Unitary\Console\Services;

use Exception;
use MaplePHP\Blunder\Exceptions\BlunderSoftException;
use MaplePHP\Unitary\Console\ConsoleBindings;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface;
use MaplePHP\Unitary\Discovery\TestDiscovery;
use MaplePHP\Unitary\Interfaces\BodyInterface;
use MaplePHP\Unitary\Renders\JUnitRenderer;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\Unit;
use Throwable;

/** @api Run discovered tests with a caller-supplied renderer. */
class RunTestService extends AbstractMainService
{
    public function run(BodyInterface $handler): ResponseInterface
    {
        $verbose = ConsoleBindings::boolProp($this->props, 'verbose');
        $failFast = ConsoleBindings::boolProp($this->props, 'failFast');
        try {
            $iterator = new TestDiscovery();
            $iterator->enableVerbose($verbose);
            $iterator->enableFailFast($failFast);
            $iterator->enableSmartSearch(ConsoleBindings::boolProp($this->props, 'smartSearch'));
            $iterator->addExcludePaths(ConsoleBindings::exclude($this->props));
            $iterator->setDiscoverPattern(ConsoleBindings::stringProp($this->props, 'discoverPattern'));

            $this->iterateTest($iterator, $handler, $verbose, $failFast);
            $exitCode = $iterator->getExitCode();
        } catch (Throwable $exception) {
            $exitCode = 1;
            if ($handler instanceof JUnitRenderer) {
                $handler->buildRunError($exception);
                if (PHP_SAPI === 'cli') {
                    fwrite(STDERR, $exception->getMessage() . PHP_EOL);
                }
            } elseif ($verbose || $failFast || !$exception instanceof Exception) {
                throw $exception;
            } else {
                $this->command->message("");
                $this->command->error("Could not iterate over tests correctly.");
                $this->command->error($exception->getMessage());
            }
        }

        // CLI Response
        if (PHP_SAPI === 'cli') {
            return $this->response->withStatus($exitCode);
        }
        // Text/Browser Response
        return $this->response;
    }

    /**
     * @throws BlunderSoftException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function iterateTest(TestDiscovery $iterator, BodyInterface $handler, bool $verbose, bool $failFast): void
    {
        $workingDir = ConsoleBindings::workingDirectory($this->request);
        $resolvedDir = realpath($workingDir);
        $workingDir = $resolvedDir === false ? $workingDir : $resolvedDir;
        $projectDir = Helpers::projectDirectory($workingDir);
        $path = ConsoleBindings::testPath($workingDir, $projectDir, $this->args, $this->configs->getProps());
        $errorsOnly = ConsoleBindings::boolProp($this->props, 'errorsOnly') && !$handler instanceof JUnitRenderer;
        $show = ConsoleBindings::stringProp($this->props, 'show');
        $alwaysShowFiles = ConsoleBindings::boolProp($this->props, 'alwaysShowFiles');

        $iterator->executeAll(
            $path,
            $projectDir,
            static function (string $file) use ($handler, $errorsOnly, $failFast, $show, $verbose, $alwaysShowFiles): Unit {
                $unit = new Unit($handler);
                $unit->setShowErrorsOnly($errorsOnly);
                $unit->setFailFast($failFast);
                $unit->setShow($show);
                $unit->setFile($file);
                $unit->setVerbose($verbose);
                $unit->setAlwaysShowFiles($alwaysShowFiles);
                return $unit;
            }
        );
    }

}
