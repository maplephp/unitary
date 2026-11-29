<?php

namespace MaplePHP\Unitary\Console\Controllers;

use MaplePHP\Http\ResponseFactory;
use MaplePHP\Http\Uri;
use MaplePHP\Prompts\Themes\Blocks;
use MaplePHP\Unitary\Console\Enum\Severity;
use MaplePHP\Unitary\Console\Services\AuditService;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/**
 * @psalm-import-type Finding from AuditService
 * @api Default audit controller for custom console routes.
 */
class AuditController extends DefaultController
{
    /**
     * CLI status 0 means clean or inventory completed, 1 means findings and 2 means audit failure.
     *
     * @return ResponseInterface
     */
    public function index(AuditService $service)
    {
        $response = (new ResponseFactory($this->command->getStream()))->createResponse(200);
        if (array_key_exists('help', $this->args)) {
            $this->help();
            return $response;
        }
        $uri = $this->request->getUri();
        if ($uri instanceof Uri) {
            $service = $service->withWorkingDirectory($uri->getDir());
        }

        try {
            switch ($this->props?->get('type')) {
                case "supply-chain":
                case "dependencies":
                    $this->supplyChain($service);
                    return $response;
                case "security":
                case "severities":
                case "vulnerabilities":
                case "cve":
                    $findings = $service->getSeverities();
                    $this->showVulnerabilities($findings);
                    return $findings === [] ? $response : $response->withStatus(PHP_SAPI === 'cli' ? 1 : 422);
                default:
                    if (array_key_exists('type', $this->args)) {
                        throw new RuntimeException('Expected --type=security or --type=dependencies.');
                    }
                    $this->help();
                    return $response;
            }
        } catch (Throwable $exception) {
            $this->command->error('Audit failed: ' . $exception->getMessage());
            return $response->withStatus(PHP_SAPI === 'cli' ? 2 : 503);
        }
    }

    /**
     * Help page for Audit
     *
     * @return void
     */
    public function help(): void
    {
        $blocks = new Blocks($this->command);
        $blocks->addHeadline("\n--- Unitary Audit Help ---");

        $blocks->addSection("Options", function (Blocks $inst) {
            return $inst->addOption("--type", "security, dependencies");
        });

        $blocks->addSection("Some examples", function (Blocks $inst) {
            return $inst
                ->addExamples(
                    "php vendor/bin/unitary audit --type=security",
                    "Scan project for vulnerabilities (CVE scan)"
                )->addExamples(
                    "php vendor/bin/unitary audit --type=dependencies",
                    "Inspect dependency tree and supply-chain footprint."
                );
        });
        $blocks->addSpace();
    }

    /**
     * Package Vulnerability Audit
     *
     * @param AuditService $service
     * @return void
     */
    public function vulnerabilityAudit(AuditService $service): void
    {
        $this->showVulnerabilities($service->getSeverities());
    }

    /**
     * @param list<Finding> $cveData
     */
    private function showVulnerabilities(array $cveData): void
    {
        $severityCount = count($cveData);
        $blocks = new Blocks($this->command);

        $this->command->message("");
        $blocks->addHeadline("Unitary Security Audit");

        if ($severityCount > 0) {
            $this->command->message("");
            foreach ($cveData as $row) {
                $blocks->addRow(function (Blocks $inst) use ($row) {
                    $severity = $row['severity'];
                    return $inst
                        ->addCell("Title", $row['title'])
                        ->addCell("Package", $row['package'])
                        ->addCell("Version", $row['version'])
                        ->addCell("Severity", $severity instanceof Severity
                            ? $inst->severityLevel($severity->value, $severity->title())
                            : $severity)
                        ->addCell("CVE ID", $row['id'])
                        ->addCell("Link", $row['link']);
                });
            }

            $this->command->message(
                $this->command->getAnsi()->style(['bold', 'brightRed'], "$severityCount vulnerabilities detected")
            );

            $this->command->message(
                $this->command->getAnsi()->italic("Update affected packages to resolve the issues.")
            );

        } else {
            $blocks->addText("No matching advisories found in Packagist.", "green");
        }
        $this->command->message("");
    }

    /**
     * List all dependencies that you are using through composer
     *
     * @param AuditService $service
     * @return void
     */
    public function supplyChain(AuditService $service): void
    {
        $data = $service->dependencyCheck();
        $total = count($data);

        $blocks = new Blocks($this->command);
        $blocks->addSpace();
        $blocks->addHeadline("Unitary Dependency Audit");
        $blocks->addSection("Installed packages", function (Blocks $inst) use ($data) {
            foreach ($data as $row) {
                $inst = $inst->addOption($row['package'], "v{$row['version']}");
            }
            return $inst;
        });

        $blocks->addSpace();
        $blocks->addText($this->command->getAnsi()->style(["bold"], "Total packages: ") . $total);
        $blocks->addSpace();
    }

}
