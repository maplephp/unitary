<?php

namespace MaplePHP\Unitary\Console\Controllers;

use Psr\Http\Message\ResponseInterface;
use MaplePHP\Prompts\Themes\Blocks;
use MaplePHP\Unitary\Console\ConsoleBindings;
use MaplePHP\Unitary\Support\Helpers;
use MaplePHP\Unitary\Console\Services\RunTestService;
use MaplePHP\Unitary\Renders\SilentRender;
use MaplePHP\Unitary\Support\TestUtils\CodeCoverage;

/** @api Default coverage controller for custom console routes. */
class CoverageController extends DefaultController
{
    /**
     * Code Coverage Controller
     */
    public function index(RunTestService $service, ResponseInterface $response): ResponseInterface
    {
        if(isset($this->args['help'])) {
            $this->help();
            return $response;
        }

        $workingDir = ConsoleBindings::workingDirectory($this->request);
        $project = Helpers::projectDirectory($workingDir);
        $coverage = new CodeCoverage($project);
        $source = ConsoleBindings::stringProp($this->props, 'coveragePath');
        if ($source !== null) {
            $base = isset($this->args['coverage-path']) ? $workingDir : $project;
            $source = Helpers::resolvePath($source, $base);
            if (realpath($source) === false) {
                $this->command->error("Coverage path does not exist: " . $source);
                return $response->withStatus(PHP_SAPI === 'cli' ? 1 : 400);
            }
        }
        $coverage->start($source ?? $coverage->sourceDirectoryForTests(is_string($this->path) ? $this->path : false));
        if ($coverage->hasIssue()) {
            $this->command->error("Error: Code coverage is not reachable");
            $this->command->error("Reason: " . $coverage->getIssue()->message());
            return $response->withStatus(PHP_SAPI === 'cli' ? 1 : 503);
        }
        try {
            $response = $service->run(new SilentRender());
        } finally {
            $coverage->end();
        }
        $result = $coverage->getResponse();
        if ($result !== false) {
            $this->outputBody($result);
        }
        $this->command->message("");

        return $response;
    }

    /**
     * Help page for coverage
     *
     * @return void
     */
    public function help(): void
    {
        $blocks = new Blocks($this->command);
        $blocks->addSpace();
        $blocks->addHeadline("--- Unitary Code Coverage Help ---");
        $blocks->addText("Code coverage shows how much of your code was executed during tests, helping you see what’s tested and what isn’t.", "grey");
        $blocks->addSection("Options", function (Blocks $inst) {
            return $inst->addOption("--coverage-path=<path>", "Limit measured source files independently of --path.");
        });
        $blocks->addSection("Some examples", function (Blocks $inst) {
            return $inst
                ->addExamples(
                    "php vendor/bin/unitary coverage",
                    "Measure executed lines in project files loaded during tests"
                );
        });
        $blocks->addSpace();
    }

    /**
     * Will output the main body response in CLI
     *
     * @param array{totalLines: int, executedLines: int, percent: float|int} $result
     * @return void
     */
    private function outputBody(array $result): void
    {
        $block = new Blocks($this->command);
        $block->addSection("Code coverage", function (Blocks $block) use ($result) {
            return $block->addList("Total lines:", (string)$result['totalLines'])
                ->addList("Executed lines:", (string)$result['executedLines'])
                ->addList("Code coverage percent:", (string)$result['percent'] . "%");
        });
    }
}
