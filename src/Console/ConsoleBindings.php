<?php

declare(strict_types=1);

namespace MaplePHP\Unitary\Console;

use MaplePHP\Emitron\Contracts\ConfigPropsInterface;
use MaplePHP\Http\Request;
use MaplePHP\Http\Uri;
use MaplePHP\Unitary\Support\Helpers;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\RequestInterface;
use UnexpectedValueException;

/** @internal */
final class ConsoleBindings
{
    /**
     * @template T of object
     * @param class-string<T> $type
     * @return T
     */
    public static function get(ContainerInterface $container, string $name, string $type): object
    {
        $value = $container->get($name);
        if (!$value instanceof $type) {
            throw new UnexpectedValueException("The console binding '$name' must implement $type.");
        }
        return $value;
    }

    public static function args(ContainerInterface $container): array
    {
        $args = $container->get('args');
        if (!is_array($args)) {
            throw new UnexpectedValueException("The console binding 'args' must be an array.");
        }
        return $args;
    }

    public static function props(ContainerInterface $container): ?ConfigPropsInterface
    {
        $props = $container->get('props');
        if ($props !== null && !$props instanceof ConfigPropsInterface) {
            throw new UnexpectedValueException("The console binding 'props' must implement ConfigPropsInterface.");
        }
        return $props;
    }

    public static function set(ContainerInterface $container, string $name, object $value): void
    {
        $set = [$container, 'set'];
        if (!is_callable($set)) {
            throw new UnexpectedValueException('The console container must support registering bindings.');
        }
        $set($name, $value);
    }

    public static function workingDirectory(RequestInterface $request): string
    {
        $uri = $request->getUri();
        if ($uri instanceof Uri) {
            return $uri->getDir();
        }

        $getDir = [$uri, 'getDir'];
        if (!is_callable($getDir)) {
            throw new UnexpectedValueException('The console request URI must provide a working directory.');
        }
        $directory = $getDir();
        if (!is_string($directory)) {
            throw new UnexpectedValueException('The console working directory must be a string.');
        }
        return $directory;
    }

    public static function cliKeyword(RequestInterface $request): string
    {
        if ($request instanceof Request) {
            $keyword = $request->getCliKeyword();
        } else {
            $getKeyword = [$request, 'getCliKeyword'];
            if (!is_callable($getKeyword)) {
                throw new UnexpectedValueException('The console request must provide a CLI keyword.');
            }
            $keyword = $getKeyword();
        }
        if (!is_string($keyword)) {
            throw new UnexpectedValueException('The console CLI keyword must be a string.');
        }
        return $keyword;
    }

    public static function cliArgs(RequestInterface $request): array
    {
        if ($request instanceof Request) {
            return $request->getCliArgs();
        }

        $getArgs = [$request, 'getCliArgs'];
        if (!is_callable($getArgs)) {
            throw new UnexpectedValueException('The console request must provide CLI arguments.');
        }
        $args = $getArgs();
        if (!is_array($args)) {
            throw new UnexpectedValueException('The console CLI arguments must be an array.');
        }
        return $args;
    }

    public static function testPath(
        string $workingDir,
        string $projectDir,
        array $args,
        ?ConfigPropsInterface $props
    ): string {
        $requested = $args['path'] ?? null;
        if ($requested !== null && !is_scalar($requested)) {
            throw new UnexpectedValueException("The console option 'path' must be a string.");
        }
        return Helpers::testPath(
            $workingDir,
            $projectDir,
            $requested === null ? null : (string)$requested,
            self::stringProp($props, 'path')
        );
    }

    public static function stringProp(?ConfigPropsInterface $props, string $key): ?string
    {
        $value = self::prop($props, $key);
        if ($value === null || is_string($value)) {
            return $value;
        }
        throw new UnexpectedValueException("The console option '$key' must be a string.");
    }

    public static function boolProp(?ConfigPropsInterface $props, string $key): bool
    {
        $value = self::prop($props, $key);
        if ($value === null || is_scalar($value)) {
            return (bool)$value;
        }
        throw new UnexpectedValueException("The console option '$key' must be a boolean.");
    }

    public static function exclude(?ConfigPropsInterface $props): array|string|null
    {
        $value = self::prop($props, 'exclude');
        if ($value === null || is_array($value) || is_string($value)) {
            return $value;
        }
        throw new UnexpectedValueException("The console option 'exclude' must be a string or an array.");
    }

    private static function prop(?ConfigPropsInterface $props, string $key): mixed
    {
        // Emitron declares a mixed return type for get() but documents it as an array.
        return $props?->get($key);
    }
}
