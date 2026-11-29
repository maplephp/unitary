<?php

use MaplePHP\Unitary\Console\Controllers\AuditController;
use MaplePHP\Unitary\Console\Controllers\CoverageController;
use MaplePHP\Unitary\Console\Controllers\HelpController;
use MaplePHP\Unitary\Console\Controllers\RunTestController;
use MaplePHP\Unitary\Console\Controllers\TemplateController;
use MaplePHP\Unitary\Support\Router;

if (!isset($router) || !$router instanceof Router) {
    throw new LogicException('The console router file requires a router instance.');
}

// Bind Middleware to router with `with(TestMiddleware::class)`
// use MaplePHP\Unitary\Console\Middlewares\TestMiddleware;
// $router->map(["", "test", "run"], [RunTestController::class, "run"])->with(TestMiddleware::class)

return $router
    ->map("audit", [AuditController::class, "index"])
    ->map("coverage", [CoverageController::class, "index"])
    ->map("template", [TemplateController::class, "index"])
    ->map(["", "test", "run"], [RunTestController::class, "index"])
    ->map("help", [HelpController::class, "index"])
    ->map("__404", [HelpController::class, "notFound"]);
