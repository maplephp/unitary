<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use MaplePHP\Prompts\Command;
use MaplePHP\Unitary\Console\ConsoleBindings;

/** @api Default command binding for custom console middleware stacks. */
class AddCommandMiddleware implements MiddlewareInterface
{
    private ContainerInterface $container;
    private StreamInterface $stream;

    /**
     * Get the active Container and Stream instance with the Dependency injector
     *
     * @param ContainerInterface $container
     * @param StreamInterface $stream
     */
    public function __construct(ContainerInterface $container, StreamInterface $stream)
    {
        $this->container = $container;
        $this->stream = $stream;
    }

    /**
     * Will bind current Stream to the Command CLI library class
     * this is initialized and passed to the Container
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        ConsoleBindings::set($this->container, "command", new Command($this->stream));
        return $handler->handle($request);
    }
}
