<?php

namespace MaplePHP\Unitary\Console\Controllers;

use MaplePHP\Emitron\Contracts\ConfigPropsInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use MaplePHP\Emitron\Contracts\DispatchConfigInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use MaplePHP\Prompts\Command;
use MaplePHP\Validate\Validator;
use MaplePHP\Unitary\Console\ConsoleBindings;
use MaplePHP\Unitary\Support\Helpers;
use ReflectionClass;
use UnexpectedValueException;

abstract class DefaultController
{
    protected readonly ServerRequestInterface|RequestInterface $request;
    protected readonly ContainerInterface $container;
    protected Command $command;
    protected DispatchConfigInterface $configs;
    protected array $args;
    protected ?ConfigPropsInterface $props = null;
    protected string|bool $path;

    /**
     * Set some data type safe object that comes from container and the dispatcher
     *
     * @param ContainerInterface $container
     * @param ResponseInterface $response
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws \ErrorException
     */
    public function __construct(ContainerInterface $container, ResponseInterface $response)
    {
        $this->container = $container;
        $this->args = ConsoleBindings::args($container);
        $this->props = ConsoleBindings::props($container);
        $this->command = ConsoleBindings::get($container, 'command', Command::class);
        $this->request = ConsoleBindings::get($container, 'request', RequestInterface::class);
        $this->configs = ConsoleBindings::get($container, 'configuration', DispatchConfigInterface::class);
        $workingDir = ConsoleBindings::workingDirectory($this->request);
        $this->path = realpath(ConsoleBindings::testPath(
            $workingDir,
            Helpers::projectDirectory($workingDir),
            $this->args,
            $this->configs->getProps()
        ));
        $this->forceShowHelp($response);
    }

    /**
     * This is a temporary solution that will show help if a user
     * writes a wrong argv param in CLI
     *
     * @param ResponseInterface $response
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws \ErrorException
     */
    protected function forceShowHelp(ResponseInterface $response): void
    {
        if (!Validator::value((string)$response->getStatusCode())->isHttpSuccess()) {
            $props = $this->configs->getProps();
            $helpClass = ConsoleBindings::stringProp($props, 'helpController') ?? HelpController::class;
            if (!class_exists($helpClass)) {
                throw new UnexpectedValueException("The console help controller '$helpClass' does not exist.");
            }
            $controller = new ReflectionClass($helpClass);
            $help = $controller->getConstructor() === null
                ? $controller->newInstance()
                : $controller->newInstance($this->container, $response->withStatus(200));
            $index = [$help, 'index'];
            if (!is_callable($index)) {
                throw new UnexpectedValueException("The console help controller '$helpClass' must provide an index action.");
            }
            $index();
            exit(1);
        }
    }
}
