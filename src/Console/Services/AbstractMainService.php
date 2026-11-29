<?php

namespace MaplePHP\Unitary\Console\Services;

use MaplePHP\Emitron\Contracts\ConfigPropsInterface;
use MaplePHP\Unitary\Console\ConsoleBindings;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use MaplePHP\Emitron\Contracts\DispatchConfigInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use MaplePHP\Prompts\Command;

abstract class AbstractMainService
{
    protected ResponseInterface $response;
    protected ContainerInterface $container;
    protected array $args;
    protected Command $command;
    protected DispatchConfigInterface $configs;
    protected ServerRequestInterface|RequestInterface $request;
    protected ?ConfigPropsInterface $props = null;

    /**
     * @throws NotFoundExceptionInterface
     * @throws ContainerExceptionInterface
     */
    public function __construct(ResponseInterface $response, ContainerInterface $container)
    {
        $this->response = $response;
        $this->container = $container;
        $this->args = ConsoleBindings::args($this->container);
        $this->request = ConsoleBindings::get($this->container, 'request', RequestInterface::class);
        $this->configs = ConsoleBindings::get($this->container, 'configuration', DispatchConfigInterface::class);
        $this->command = ConsoleBindings::get($this->container, 'command', Command::class);
        $this->props = ConsoleBindings::props($this->container);
    }

}
