<?php

/**
 * Unit — Part of the MaplePHP Unitary Kernel/ Dispatcher,
 * A simple and fast dispatcher, will work great for this solution
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */

declare(strict_types=1);

namespace MaplePHP\Unitary\Console;

use Exception;
use MaplePHP\Emitron\DispatchConfig;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\Config\ConfigProps;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use MaplePHP\Unitary\Support\Router;
use Psr\Container\ContainerInterface;
use MaplePHP\Emitron\Kernel as EmitronKernel;

/** @api Console entry point for callers supplying requests and middleware. */
class Kernel
{
    private ContainerInterface $container;
    private array $userMiddlewares;
    private ?DispatchConfig $config;

    /**
     * Unitary kernel file
     *
     * @param ContainerInterface $container
     * @param array $userMiddlewares
     * @param DispatchConfig|null $dispatchConfig
     */
    public function __construct(
        ContainerInterface $container,
        array $userMiddlewares = [],
        ?DispatchConfig $dispatchConfig = null,
    ) {
        $this->container = $container;
        $this->userMiddlewares = $userMiddlewares;
        $this->config = $dispatchConfig;
    }

    /**
     * This will run Emitron kernel with Unitary configuration
     *
     * @param ServerRequestInterface $request
     * @param StreamInterface|null $stream
     * @return void
     * @throws Exception
     */
    public function run(ServerRequestInterface $request, ?StreamInterface $stream = null): void
    {
        if ($this->config === null) {
            $this->config = $this->configuration($request);
        }
        // A redirected stdout can seek but is write-only. Emitron reads seekable response
        // bodies back at emission, so give it a readable stream for this case.
        if ($stream === null && PHP_SAPI === 'cli' && stream_get_meta_data(STDOUT)['seekable']) {
            $stream = new Stream(Stream::TEMP);
        }
        $kernel = new EmitronKernel($this->container, $this->userMiddlewares, $this->config);
        $kernel->run($request, $stream);
    }

    /**
     * This is the default unitary configuration
     *
     * @param ServerRequestInterface $request
     * @return DispatchConfig
     * @throws Exception
     */
    private function configuration(ServerRequestInterface $request): DispatchConfig
    {
        $config = new DispatchConfig(EmitronKernel::getConfigFilePath(), ConfigProps::class);
        return $config
            ->setRouter(function (string $routerFile) use ($request): Router {
                $args = ConsoleBindings::cliArgs($request);
                $keyword = ConsoleBindings::cliKeyword($request);
                if (array_key_exists('help', $args) && in_array($keyword, ['', 'test', 'run'], true)) {
                    $keyword = 'help';
                    unset($args['help']);
                }
                return $this->loadRouter($routerFile, [
                    'router' => new Router($keyword, $args),
                    'request' => $request,
                    'args' => $args,
                    'keyword' => $keyword,
                ]);
            })
            ->setProp('exitCode', 0);
    }

    /**
     * @param array{router: Router, request: ServerRequestInterface, args: array, keyword: string} $scope
     */
    private function loadRouter(string $routerFile, array $scope): Router
    {
        if (!is_file($routerFile)) {
            throw new Exception('The routes file (' . $routerFile . ') is missing.');
        }
        // Keep the router and request data in the scope of custom route files.
        extract($scope, EXTR_SKIP);
        $newRouterInst = require $routerFile;
        if (!$newRouterInst instanceof Router) {
            throw new \RuntimeException('You need to return the router instance ' .
                'at the end of the router file (' . $routerFile . ').');
        }
        return $newRouterInst;
    }
}
