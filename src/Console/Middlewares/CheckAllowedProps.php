<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use MaplePHP\Emitron\Contracts\DispatchConfigInterface;
use MaplePHP\Http\ResponseFactory;
use MaplePHP\Prompts\Command;
use MaplePHP\Unitary\Console\ConsoleBindings;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/** @api Default option validation for custom console middleware stacks. */
class CheckAllowedProps implements MiddlewareInterface
{

    protected DispatchConfigInterface $configs;
    protected array $args;
    private ContainerInterface $container;

    /**
     * Get the active Container instance with the Dependency injector
     *
     * @param ContainerInterface $container
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
        $this->args = ConsoleBindings::args($container);
        $this->configs = ConsoleBindings::get($container, 'configuration', DispatchConfigInterface::class);
    }

    /**
     * Reject unknown options before dispatching the command.
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $props = $this->configs->getProps();
        foreach (array_keys($this->args) as $key) {
            if ($key !== 'help' && ($props === null || $props->hasProp((string)$key) === false)) {
                $command = ConsoleBindings::get($this->container, 'command', Command::class);
                $command->error("Unknown option --$key.");
                return (new ResponseFactory($command->getStream()))->createResponse(PHP_SAPI === 'cli' ? 1 : 404);
            }
        }
        return $handler->handle($request);
    }
}
