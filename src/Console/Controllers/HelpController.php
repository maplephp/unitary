<?php

namespace MaplePHP\Unitary\Console\Controllers;

use MaplePHP\Unitary\Console\ConsoleBindings;
use Psr\Http\Message\ResponseInterface;
use MaplePHP\Prompts\Themes\Blocks;

/** @api Default help controller, replaceable through configuration or custom routes. */
class HelpController extends DefaultController
{
    public function notFound(ResponseInterface $response): ResponseInterface
    {
        $keyword = ConsoleBindings::cliKeyword($this->request);
        $this->command->error("Unknown command '$keyword'.");
        $this->index();
        return $response->withStatus(PHP_SAPI === 'cli' ? 1 : 404);
    }

    /**
     * Main help page
     *
     * @return void
     */
    public function index(): void
    {
        $blocks = new Blocks($this->command);
        $blocks->addHeadline("\n--- Unitary Help ---");
        $blocks->addSection("Usage", "php vendor/bin/unitary [type] [options]");

        $blocks->addSection("Options", function (Blocks $inst) {
            return $inst
                ->addOption("--help", "Display this help message.")
                ->addOption("--show=<hash|name>", "Run a specific test by hash or test name.")
                ->addOption("--errors-only", "Show only failing tests, hide passed ones.")
                ->addOption("--path=<path>", "Search a directory or run a single PHP file.")
                ->addOption("--exclude=<patterns>", "Exclude files or directories using comma-separated patterns relative to the directory being scanned. Vendor directories are always excluded.")
                ->addOption("--discover-pattern=<pattern>", "Match filenames such as *Spec.php, paths such as tests/*Spec.php, or directories such as tests/. Defaults to unitary-*.php.")
                ->addOption("--smart-search", "Search from a directory or source file and try parent directories up to the project root when no tests are found.")
                ->addOption("--type", "default (cli), junit or xml")
                ->addOption("--always-show-files", "Always display full test file paths, even for passing tests.")
                ->addOption("--timezone=<region/city>", "Set default timezone (e.g. `Europe/Stockholm`). Affects date handling.")
                ->addOption("--locale=<locale>", "Set default locale (e.g. `en_US`). Affects date formatting.")
                ->addOption("--verbose", "Show all warnings, including hidden ones.")
                ->addOption("--fail-fast", "Stop immediately on the first error or exception.");
        });

        $blocks->addSection("Type list", function (Blocks $inst) {
            return $inst
                ->addOption("run", "Run all Unitary tests")
                ->addOption("template", "Show template/boilerplate Unitary test code")
                ->addOption("coverage", "Show code coverage and how much code is used")
                ->addOption("audit", "Audit vulnerabilities and dependencies");
        });

        $blocks->addSection("Some examples", function (Blocks $inst) {
            return $inst
                ->addExamples(
                    "php vendor/bin/unitary",
                    "Run all unitary tests"
                )->addExamples(
                    "php vendor/bin/unitary run",
                    "Run all unitary tests"
                )->addExamples(
                    "php vendor/bin/unitary --show=b0620ca8ef6ea7598e5ed56a530b1983",
                    "Run the test with a specific hash ID"
                )->addExamples(
                    "php vendor/bin/unitary --show=YourNameHere",
                    "Run a manually named test case"
                )->addExamples(
                    'php vendor/bin/unitary --path="tests/" --exclude="legacy/,extras/"',
                    'Run all tests under "tests/" excluding specified directories'
                );
        });
    }
}
