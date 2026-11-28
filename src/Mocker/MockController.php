<?php

/**
 * MockController — Part of the MaplePHP Unitary Testing Library
 *
 * @package:    MaplePHP\Unitary
 * @author:     Daniel Ronkainen
 * @licence:    Apache-2.0 license, Copyright © Daniel Ronkainen
 *              Don't delete this comment, it's part of the license.
 */
declare(strict_types=1);

namespace MaplePHP\Unitary\Mocker;

use BadMethodCallException;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * A controller class responsible for managing mock data for methods.
 * Provides methods to add, retrieve, and track mock data, including support for singleton access.
 */
final class MockController extends MethodRegistry
{
    private static ?MockController $instance = null;
    /** @var array<string, array<string, object>> */
    private static array $data = [];

    /**
     * Get a singleton instance of MockController
     * Creates a new instance if none exists
     *
     * @return static The singleton instance of MockController
     */
    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Get the method information
     *
     * @param string $mockIdentifier
     * @return array|bool
     */
    public static function getData(string $mockIdentifier): array|bool
    {
        $data = self::$data[$mockIdentifier] ?? false;
        if (!is_array($data)) {
            return false;
        }
        return $data;
    }

    /**
     * Get specific data item by mock identifier and method name
     *
     * @param string $mockIdentifier The identifier of the mock
     * @param string $method The method name to retrieve
     * @return mixed Returns the data item if found, false otherwise
     */
    public static function getDataItem(string $mockIdentifier, string $method): mixed
    {
        return self::$data[$mockIdentifier][$method] ?? false;
    }

    /**
     * Add or update data for a specific mock method
     *
     * @param string $mockIdentifier The identifier of the mock
     * @param string $method The method name to add data to
     * @param string $key The key of the data to add
     * @param mixed $value The value to add
     * @return void
     */
    public static function addData(string $mockIdentifier, string $method, string $key, mixed $value): void
    {
        if (isset(self::$data[$mockIdentifier][$method])) {
            self::$data[$mockIdentifier][$method]->{$key} = $value;
        }
    }

    public static function resetData(string $mockIdentifier): void
    {
        self::$data[$mockIdentifier] = [];
    }

    /**
     * Discard a mock class's configuration and call history once validation has finished.
     */
    public static function release(string $mockIdentifier): void
    {
        try {
            unset(self::$data[$mockIdentifier]);
        } finally {
            self::forgetMethods($mockIdentifier);
        }
    }

    public static function registerMethod(string $mockIdentifier, array $metadata): object
    {
        $name = $metadata['name'] ?? null;
        if (!is_string($name)) {
            throw new InvalidArgumentException('Mock method metadata requires a method name.');
        }
        $data = (object)$metadata;
        $data->mocker = $mockIdentifier;
        $data->called = 0;
        $data->arguments = [];
        $data->throw = null;
        self::$data[$mockIdentifier][$name] = $data;
        return $data;
    }

    public static function recordCall(string $mockIdentifier, string $method, array $args): object
    {
        $data = self::$data[$mockIdentifier][$method] ?? null;
        if ($data === null) {
            throw new BadMethodCallException(
                "Mock data for {$mockIdentifier}::{$method}() is unavailable. The mock may have been released."
            );
        }
        if (!is_array($data->arguments)) {
            throw new BadMethodCallException("Invalid call data for {$mockIdentifier}::{$method}().");
        }
        // Keep the values at the call boundary while the original method or wrapper uses references.
        $arguments = [];
        foreach ($args as $key => $value) {
            $arguments[$key] = $value;
        }
        $data->arguments[] = $arguments;
        $data->called = (int)$data->called + 1;
        $throwable = $data->throwable ?? null;
        if ($throwable instanceof Throwable && (!(bool)($data->throwOnce ?? false) || $data->called === 1)) {
            throw $throwable;
        }
        return $data;
    }

    public static function &resolveReturn(object $data, ?object $receiver, string $mockClass): mixed
    {
        if (is_array($data->return)) {
            // Once the sequence is exhausted, the first value remains the fallback.
            $index = (int)$data->called - 1;
            $index = array_key_exists($index, $data->return) ? $index : 0;
            // Return the stored slot so caller writes through the reference.
            $references = [&$data->return[$index]];
            $result =& $references[0];
            return $result;
        }

        $resolveDefault = $data->defaultReturn ?? null;
        if (!$resolveDefault instanceof Closure && !is_callable($resolveDefault)) {
            throw new BadMethodCallException("No default return value resolver is available for {$mockClass}.");
        }
        $default = $resolveDefault($receiver, $mockClass);
        return $default;
    }

    /**
     * Builds and manages method data for mocking
     * Decodes JSON method string and handles mock data storage with count tracking
     *
     * @param string $method JSON string containing mock method data
     * @return object Decoded method data object with updated count if applicable
     */
    public function buildMethodData(string $method, array $args = [], bool $isBase64Encoded = false): object
    {
        $method = $isBase64Encoded ? base64_decode($method) : $method;
        $data = (object)json_decode($method);

        if (isset($data->mocker) && isset($data->name)) {
            $mocker = (string)$data->mocker;
            $name = (string)$data->name;
            if (empty(self::$data[$mocker][$name])) {
                // This is outside the mocked method
                // You can prepare values here with defaults
                $data->called = 0;
                $data->arguments = [];
                $data->throw = null;
                self::$data[$mocker][$name] = $data;
                // Mocked method has trigger "once"!
            } else {
                // This is the mocked method
                // You can overwrite the default with the expected mocked values here
                if (isset(self::$data[$mocker][$name])) {
                    /** @psalm-suppress MixedArrayAssignment */
                    self::$data[$mocker][$name]->arguments[] = $args;
                    self::$data[$mocker][$name]->called = (int)self::$data[$mocker][$name]->called + 1;
                    // Mocked method has trigger "More Than" once!
                }
            }
        }
        return $data;
    }

}
