<?php

namespace MaplePHP\Unitary\Console\Middlewares;

use MaplePHP\Emitron\Configs\ConfigPropsFactory;
use MaplePHP\Emitron\Contracts\ConfigPropsInterface;
use MaplePHP\Emitron\Contracts\DispatchConfigInterface;
use MaplePHP\Emitron\DispatchConfig;
use MaplePHP\Prompts\Command;
use MaplePHP\Unitary\Console\ConsoleBindings;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use MaplePHP\Http\ResponseFactory;
use InvalidArgumentException;
use UnexpectedValueException;

/** @api Default configuration loading for custom console middleware stacks. */
class ConfigPropsMiddleware implements MiddlewareInterface
{

    protected ?ConfigPropsInterface $props = null;
    private ContainerInterface $container;

    /**
     * Get the active Container instance with the Dependency injector
     *
     * @param ContainerInterface $container
     */
    public function __construct(ContainerInterface $container)
    {
        $this->container = $container;
    }

    /**
     * Will bind current Response and Stream to the Command CLI library class
     * this is initialized and passed to the Container
     *
     * @param ServerRequestInterface $request
     * @param RequestHandlerInterface $handler
     * @return ResponseInterface
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    #[\Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $props = $this->getInitProps();
        } catch (InvalidArgumentException $exception) {
            $command = ConsoleBindings::get($this->container, 'command', Command::class);
            $command->error($exception->getMessage());
            return (new ResponseFactory($command->getStream()))->createResponse(PHP_SAPI === 'cli' ? 1 : 400);
        }
        ConsoleBindings::set($this->container, 'props', $props);
        return $handler->handle($request);
    }

    private function getInitProps(): ConfigPropsInterface
    {
        if ($this->props === null) {
            $args = ConsoleBindings::args($this->container);
            $configs = ConsoleBindings::get($this->container, 'configuration', DispatchConfigInterface::class);
            unset($args['help']);
            $props = array_merge($configs->getProps()?->toArray() ?? [], $args);
            $this->props = ConfigPropsFactory::create($props, $this->getConfigPropsClass($configs));
        }
        return $this->props;
    }

    private function getConfigPropsClass(DispatchConfigInterface $configs): ?string
    {
        if ($configs instanceof DispatchConfig) {
            return $configs->getConfigPropsClass();
        }
        $getClass = [$configs, 'getConfigPropsClass'];
        if (!is_callable($getClass)) {
            throw new UnexpectedValueException('The console configuration must provide a configuration property class.');
        }
        $class = $getClass();
        if ($class !== null && !is_string($class)) {
            throw new UnexpectedValueException('The console configuration property class must be a string.');
        }
        return $class;
    }
}
