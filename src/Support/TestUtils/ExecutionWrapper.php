<?php

/**
 * ExecutionWrapper — Part of the MaplePHP Unitary Testing Library
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */
declare(strict_types=1);

namespace MaplePHP\Unitary\Support\TestUtils;

use BadMethodCallException;
use Closure;
use Exception;
use MaplePHP\Container\Reflection;
use MaplePHP\Unitary\Support\Helpers;
use ReflectionException;

abstract class ExecutionWrapper
{
    protected Reflection $ref;
    protected object $instance;
    /** @var array<string, callable> */
    private array $methods = [];

    /**
     * Pass class and the class arguments if exists
     *
     * @param string $className
     * @param array $args
     * @throws Exception
     */
    public function __construct(string $className, array $args = [])
    {
        if (!class_exists($className)) {
            throw new Exception("Class $className does not exist.");
        }
        $this->ref = new Reflection($className);
        $this->instance = $this->createInstance($this->ref, $args);
    }

    /**
     * Will bind Closure to a class instance and directly return the Closure
     *
     * @param Closure $call
     * @return Closure
     * @throws Exception
     */
    public function bind(Closure $call): Closure
    {
        return Helpers::bindCallback($call, $this->instance);
    }

    /**
     * Overrides a method in the instance
     *
     * @param string $method
     * @param Closure $call
     * @return $this
     * @throws Exception
     */
    public function override(string $method, Closure $call): self
    {
        if (!method_exists($this->instance, $method)) {
            throw new BadMethodCallException(
                "Method '$method' does not exist in the class '" . get_class($this->instance) .
                "' and therefore cannot be overridden or called."
            );
        }
        $this->methods[$method] = $this->bind($call);
        return $this;
    }

    /**
     * Add a method to the instance, allowing it to be called as if it were a real method.
     *
     * @param string $method
     * @param Closure $call
     * @return $this
     * @throws Exception
     */
    public function add(string $method, Closure $call): self
    {
        if (method_exists($this->instance, $method)) {
            throw new BadMethodCallException(
                "Method '$method' already exists in the class '" . get_class($this->instance) .
                "'. Use the 'override' method in TestWrapper instead."
            );
        }
        $this->methods[$method] = $this->bind($call);
        return $this;
    }

    /**
     * Proxies calls to the wrapped instance or bound methods.
     *
     * @param string $name
     * @param array $arguments
     * @return mixed
     * @throws Exception
     */
    public function __call(string $name, array $arguments): mixed
    {
        if (isset($this->methods[$name])) {
            return $this->methods[$name](...$arguments);
        }

        if (method_exists($this->instance, $name)) {
            return call_user_func_array([$this->instance, $name], $arguments);
        }
        throw new Exception("Method $name does not exist.");
    }

    /**
     * Access the wrapped class and a new possible added method
     *
     * @param string $name
     * @param mixed ...$arguments
     * @return mixed
     */
    public function this(string $name, ...$arguments): mixed
    {
        return $this->__call($name, $arguments);
    }

    /**
     * Will create the main instance with dependency injection support
     *
     * @param Reflection $ref
     * @param array $args
     * @return mixed|object
     * @throws ReflectionException
     */
    final protected function createInstance(Reflection $ref, array $args): mixed
    {
        if (count($args) === 0) {
            return $ref->dependencyInjector();
        }
        return $ref->getReflect()->newInstanceArgs($args);
    }
}
