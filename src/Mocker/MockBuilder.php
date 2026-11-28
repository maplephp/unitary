<?php

/**
 * MockBuilder — Part of the MaplePHP Unitary Testing Library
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
use MaplePHP\Unitary\Support\TestUtils\DataTypeMock;
use ReflectionClass;
use ReflectionFunction;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;
use Throwable;
use UnitEnum;

/** @template-covariant T of object */
final class MockBuilder
{
    /** @var ReflectionClass<T> */
    private ReflectionClass $reflection;
    /** @var class-string<T> */
    private string $className;
    private string $mockClassName;
    /** @var array<array-key, mixed> */
    private array $constructorArgs;
    /** @var list<string> */
    private array $finalMethods = [];
    private DataTypeMock $dataTypeMock;

    /** @param class-string<T> $className */
    public function __construct(string $className, array $args = [])
    {
        $this->className = $className;
        $this->reflection = new ReflectionClass($className);
        $this->constructorArgs = $args;
        $this->dataTypeMock = new DataTypeMock();
        $this->mockClassName = "Unitary_" . uniqid() . "_Mock_" . $this->reflection->getShortName();
    }

    /**
     * Get the original declaration for validation of mock methods.
     *
     * @return ReflectionClass<T>
     */
    public function getReflectionClass(): ReflectionClass
    {
        return $this->reflection;
    }

    /** @return class-string<T> */
    public function getClassName(): string
    {
        return $this->className;
    }

    /**
     * Get the supplied constructor arguments, including arguments to wrapped instances.
     */
    public function getClassArgs(): array
    {
        return $this->constructorArgs;
    }

    /**
     * Get the generated class name used to register expectations and call data.
     */
    public function getMockedClassName(): string
    {
        return $this->mockClassName;
    }

    /** @return list<string> */
    public function getFinalMethods(): array
    {
        return $this->finalMethods;
    }

    public function hasFinal(): bool
    {
        return $this->finalMethods !== [];
    }

    /**
     * Sets a custom default for a return type, optionally limited to one method.
     */
    public function mockDataType(string $dataType, mixed $value, ?string $bindToMethod = null): self
    {
        if ($bindToMethod !== null && $bindToMethod !== '' && $bindToMethod !== '0') {
            $this->dataTypeMock = $this->dataTypeMock->withCustomBoundDefault($bindToMethod, $dataType, $value);
        } else {
            $this->dataTypeMock = $this->dataTypeMock->withCustomDefault($dataType, $value);
        }
        return $this;
    }

    /**
     * Generate the mock class and create its single configured instance.
     *
     * @return T
     */
    public function execute(): object
    {
        $this->assertCanBuild();
        $class = $this->reflection->getName();
        $marker = '\\' . GeneratedMock::class;
        $inheritance = match (true) {
            $class === GeneratedMock::class => "implements {$marker}",
            $this->reflection->isInterface() => "implements \\{$class}, {$marker}",
            default => "extends \\{$class} implements {$marker}",
        };
        $readonly = method_exists($this->reflection, 'isReadOnly') && $this->reflection->isReadOnly()
            ? "readonly "
            : "";
        $overrides = $this->generateOverrides();

        // Generated code names methods and their signatures. The registry supplies runtime values.
        eval("{$readonly}class {$this->mockClassName} {$inheritance} { {$overrides} }");
        return $this->createInstance($this->mockClassName);
    }

    /** @return T */
    private function createInstance(string $mockClass): object
    {
        if (!is_a($mockClass, GeneratedMock::class, true)) {
            throw new BadMethodCallException("{$mockClass} is not a generated mock class.");
        }
        $instance = $this->instantiateMock($mockClass);
        $original = $this->className;
        if (!$instance instanceof $original) {
            throw new BadMethodCallException("The generated mock class {$mockClass} must implement or extend {$original}.");
        }
        return $instance;
    }

    /** @param class-string<GeneratedMock> $mockClass */
    private function instantiateMock(string $mockClass): object
    {
        $constructor = $this->reflection->getConstructor();
        if ($constructor && !$constructor->isFinal() && $this->constructorArgs === []
            && $constructor->getNumberOfRequiredParameters() > 0
        ) {
            $name = $constructor->getName();
            $configuration = MethodRegistry::getMethod($this->mockClassName, $name);
            if (!$configuration?->keepOriginal && !$configuration?->getWrap()) {
                // Keep a compatible constructor signature while allowing an uninitialized double.
                MockController::recordCall($this->mockClassName, $name, []);
                return (new ReflectionClass($mockClass))->newInstanceWithoutConstructor();
            }
        }
        return new $mockClass(...$this->constructorArgs);
    }

    /**
     * Check constraints before configuration callbacks or class generation.
     */
    public function assertCanBuild(): void
    {
        if (class_exists($this->mockClassName, false)) {
            throw new BadMethodCallException("The mock for {$this->className} has already been built.");
        }

        $class = $this->reflection->getName();
        if ($this->reflection->isFinal() || $this->reflection->isTrait() || $this->reflection->isAnonymous()
            || $this->hasRestrictedInterface()
        ) {
            throw new InvalidArgumentException("Cannot create a mock for {$class}.");
        }

        foreach ($this->reflection->getProperties() as $property) {
            if (method_exists($property, 'isAbstract') && $property->isAbstract()) {
                throw new InvalidArgumentException("Cannot mock {$class} with abstract property " . '$' . $property->getName() . ".");
            }
        }

        $constructor = $this->reflection->getConstructor();
        if ($constructor && !$constructor->isPublic() && ($constructor->isPrivate() || $constructor->isFinal())) {
            throw new InvalidArgumentException("Cannot mock {$class} with an inaccessible constructor.");
        }
    }

    private function hasRestrictedInterface(): bool
    {
        if (!$this->reflection->isInterface()) {
            return false;
        }

        $interfaces = [$this->reflection->getName(), ...$this->reflection->getInterfaceNames()];
        if (array_intersect($interfaces, [\Throwable::class, \UnitEnum::class, \DateTimeInterface::class])) {
            return true;
        }

        // PHP requires classes implementing Traversable to implement one of its two iteration APIs.
        return in_array(\Traversable::class, $interfaces, true)
            && !array_intersect($interfaces, [\Iterator::class, \IteratorAggregate::class]);
    }

    private function generateOverrides(): string
    {
        $overrides = '';
        $this->finalMethods = [];
        MockController::resetData($this->mockClassName);
        foreach ($this->reflection->getMethods() as $method) {
            $name = $method->getName();
            $configuration = MethodRegistry::getMethod($this->mockClassName, $name);
            $this->validateConfiguration($method, $configuration);
            $canOverride = !$method->isFinal() && !$method->isPrivate();
            if ($method->isFinal()) {
                $this->finalMethods[] = $name;
            }
            if (!$canOverride && $configuration === null) {
                continue;
            }

            $data = $this->getMethodInfoAsArray($method);
            $data['return'] = $configuration?->return;
            $data['keepOriginal'] = $configuration?->keepOriginal ?? false;
            $data['throwOnce'] = $configuration?->throwOnce ?? false;
            $data['throwable'] = $configuration?->getThrowable();
            $data['wrapper'] = $configuration?->getWrap();
            if ($canOverride && !$method->isConstructor() && !$method->isDestructor()
                && !$data['keepOriginal'] && $data['return'] === null && $data['wrapper'] === null
            ) {
                $data['defaultReturn'] = $this->createDefaultReturn($method);
            }
            MockController::registerMethod($this->mockClassName, $data);

            if ($canOverride) {
                $overrides .= $this->generateOverride($method, $configuration, $data['parameters']);
            }
        }

        if (!$this->reflection->hasMethod('__call')) {
            $class = var_export($this->reflection->getName(), true);
            $overrides .= '
                public function __call(string $name, array $arguments)
                {
                    throw new \BadMethodCallException("Method \'$name\' does not exist in class " . ' . $class . ');
                }
            ';
        }
        return $overrides;
    }

    private function validateConfiguration(ReflectionMethod $method, ?MockedMethod $configuration): void
    {
        if ($configuration === null) {
            return;
        }

        $name = $method->getDeclaringClass()->getName() . '::' . $method->getName();
        if (($method->isPrivate() || $method->isFinal())
            && ($configuration->called !== null || $configuration->arguments !== [])
        ) {
            throw new BadMethodCallException("Cannot track calls to {$name}.");
        }

        if ($method->isPrivate() && ($configuration->hasReturn() || $configuration->getThrowable()
            || $configuration->getWrap() || $configuration->keepOriginal)
        ) {
            throw new BadMethodCallException("Cannot change the behavior of private method {$name}.");
        }

        if ($configuration->keepOriginal && $method->isAbstract()) {
            throw new BadMethodCallException("Cannot keep the original behavior of abstract method {$name}.");
        }

        if (!$method->isFinal() && $configuration->hasReturn()
            && ($method->isConstructor() || $method->isDestructor() || in_array($this->getReturnType($method), ['void', 'never'], true))
        ) {
            throw new BadMethodCallException("Cannot configure a return value for {$name}.");
        }
    }

    /** @param list<array{name: string, default: mixed, ...}> $parameters */
    private function generateOverride(ReflectionMethod $method, ?MockedMethod $configuration, array $parameters): string
    {
        $name = $method->getName();
        $type = $this->getReturnType($method);
        $signature = $type === '' ? '' : ": {$type}";
        $visibility = $method->isPublic() || $method->isConstructor() ? 'public' : 'protected';
        $static = $method->isStatic() ? ' static' : '';
        $reference = $method->returnsReference() ? '&' : '';
        $keepOriginal = $configuration?->keepOriginal ?? false;
        $wrapper = $configuration?->getWrap();
        $isVoid = $method->isConstructor() || $method->isDestructor() || $type === 'void';
        $return = $isVoid || $type === 'never' ? '' : 'return ';
        $receiver = $method->isStatic() ? 'null' : '$this';

        $args = '$__unitaryArgs';
        $data = '$__unitaryData';
        $result = '$__unitaryResult';
        $parameterNames = array_column($parameters, 'name');
        while (in_array(substr($args, 1), $parameterNames, true)
            || in_array(substr($data, 1), $parameterNames, true)
            || in_array(substr($result, 1), $parameterNames, true)
        ) {
            $args .= '_';
            $data .= '_';
            $result .= '_';
        }

        $parameterList = [];
        $prepareArguments = "{$args} = func_get_args();";
        $scope = $method->getDeclaringClass();
        foreach ($method->getParameters() as $index => $parameter) {
            $parameterList[] = $this->renderParameter($parameter, $scope, $parameters[$index]['default']);
            $variable = '$' . $parameter->getName();
            // func_get_args() drops named variadic arguments and gives us copies of references.
            if ($parameter->isVariadic()) {
                $prepareArguments .= "
                    {$args} = \\array_merge(\\array_slice({$args}, 0, {$index}), {$variable});";
            } elseif ($parameter->isPassedByReference()) {
                $prepareArguments .= "
                    if (\\array_key_exists({$index}, {$args})) {
                        {$args}[{$index}] =& {$variable};
                    }";
            }
        }

        $controller = '\\' . MockController::class;
        $mockClass = var_export($this->mockClassName, true);
        $methodName = var_export($name, true);
        $record = "{$controller}::recordCall({$mockClass}, {$methodName}, {$args});";
        if ($method->isDestructor()) {
            // PHP may run this destructor after the mock has been released.
            $record = "if ({$controller}::getDataItem({$mockClass}, {$methodName}) === false) {
                return;
            } {$record}";
        }
        $behavior = '';
        if ($keepOriginal) {
            $behavior = "{$return}parent::{$name}(...{$args});";
        } elseif ($wrapper !== null) {
            $closure = "{$controller}::getDataItem({$mockClass}, {$methodName})->wrapper";
            $invoke = "({$closure})(...{$args})";
            // A by-value wrapper can still supply the value for a reference-returning double.
            $behavior = $method->returnsReference() && !(new ReflectionFunction($wrapper))->returnsReference()
                ? "{$result} = {$invoke}; return {$result};"
                : "{$return}{$invoke};";
        } elseif (!$isVoid && $type !== 'never') {
            $record = "{$data} = {$record}";
            $behavior = "return {$controller}::resolveReturn({$data}, {$receiver}, static::class);";
        }

        if ($type === 'never') {
            $message = var_export("Mocked method {$this->className}::{$name}() must throw or terminate.", true);
            $behavior .= "throw new \\BadMethodCallException({$message});";
        }

        $parameterList = implode(', ', $parameterList);
        return "
            {$visibility}{$static} function {$reference}{$name}({$parameterList}){$signature}
            {
                {$prepareArguments}
                {$record}
                {$behavior}
            }
        ";
    }

    private function renderParameter(ReflectionParameter $parameter, ReflectionClass $scope, mixed $default): string
    {
        $type = $parameter->getType();
        $prefix = $type ? $this->renderType($type, $scope) . ' ' : '';
        $reference = $parameter->isPassedByReference() ? '&' : '';
        $variadic = $parameter->isVariadic() ? '...' : '';
        $name = '$' . $parameter->getName();
        $value = $parameter->isDefaultValueAvailable() ? ' = ' . var_export($default, true) : '';
        return "{$prefix}{$reference}{$variadic}{$name}{$value}";
    }

    private function getReturnType(ReflectionMethod $method): string
    {
        $type = $method->getReturnType() ?? $method->getTentativeReturnType();
        return $type === null ? '' : $this->renderType($type, $method->getDeclaringClass());
    }

    private function renderType(ReflectionType $type, ReflectionClass $scope): string
    {
        if ($type instanceof ReflectionNamedType) {
            $name = $this->resolveTypeName($type, $scope);
            $name = $type->isBuiltin() || $name === 'static' ? $name : '\\' . $name;
            return $type->allowsNull() && !in_array($name, ['mixed', 'null'], true) ? '?' . $name : $name;
        }
        if (!$type instanceof ReflectionUnionType && !$type instanceof ReflectionIntersectionType) {
            throw new InvalidArgumentException("Unsupported reflection type: " . $type::class);
        }

        $types = [];
        foreach ($type->getTypes() as $member) {
            $rendered = $this->renderType($member, $scope);
            $types[] = $member instanceof ReflectionIntersectionType ? '(' . $rendered . ')' : $rendered;
        }
        return implode($type instanceof ReflectionUnionType ? '|' : '&', $types);
    }

    private function resolveTypeName(ReflectionNamedType $type, ReflectionClass $scope): string
    {
        $name = $type->getName();
        if ($name === 'self') {
            return $scope->getName();
        }
        if ($name === 'parent') {
            $parent = $scope->getParentClass();
            if ($parent === false) {
                throw new InvalidArgumentException("Cannot resolve parent type for {$scope->getName()}.");
            }
            return $parent->getName();
        }
        return $name;
    }

    private function createDefaultReturn(ReflectionMethod $method): Closure
    {
        $type = $method->getReturnType() ?? $method->getTentativeReturnType();
        if ($type === null) {
            return static fn () => 'MockedValue';
        }

        $defaults = $this->dataTypeMock;
        return fn (?object $receiver, string $mockClass): mixed => $this->resolveDefault($method, $type, $defaults, $receiver, $mockClass);
    }

    private function resolveDefault(
        ReflectionMethod $method,
        ReflectionType $type,
        DataTypeMock $defaults,
        ?object $receiver,
        string $mockClass
    ): mixed {
        $name = $method->getName();
        $scope = $method->getDeclaringClass();
        $failure = null;
        $alternatives = $type instanceof ReflectionUnionType ? $type->getTypes() : [$type];
        foreach ($alternatives as $alternative) {
            if ($alternative instanceof ReflectionIntersectionType) {
                foreach ($alternative->getTypes() as $member) {
                    $memberName = $this->resolveTypeName($member, $scope);
                    if (!$receiver instanceof $memberName) {
                        continue 2;
                    }
                }
                return $receiver;
            }
            if (!$alternative instanceof ReflectionNamedType) {
                throw new InvalidArgumentException("Unsupported reflection type: " . $alternative::class);
            }

            $typeName = $this->resolveTypeName($alternative, $scope);
            if ($defaults->hasMockValue($typeName, $name)) {
                return $defaults->getMockValue($typeName, $name);
            }
            if ($typeName === 'mixed' || $typeName === 'null') {
                return null;
            }
            if ($typeName === 'true' || $typeName === 'false') {
                return $typeName === 'true';
            }
            if ($typeName === 'static') {
                return $receiver ?? $this->createInstance($mockClass);
            }

            if (class_exists($typeName)) {
                if (is_a($mockClass, $typeName, true)) {
                    return $receiver ?? $this->createInstance($mockClass);
                }
                $returnClass = new ReflectionClass($typeName);
                if ($returnClass->isInstantiable() && ($returnClass->getConstructor()?->getNumberOfRequiredParameters() ?? 0) === 0) {
                    try {
                        return $returnClass->newInstance();
                    } catch (Throwable $exception) {
                        $failure = $exception;
                    }
                }
            } elseif (interface_exists($typeName, false) && is_a($mockClass, $typeName, true)) {
                return $receiver ?? $this->createInstance($mockClass);
            }
        }

        if ($type->allowsNull()) {
            return null;
        }

        throw new BadMethodCallException(
            "Cannot supply a default return value for {$scope->getName()}::{$name}() ({$type}). Configure willReturn() or keepOriginal().",
            0,
            $failure
        );
    }

    private function readParameterDefault(ReflectionParameter $parameter, bool $render): mixed
    {
        if (!$parameter->isDefaultValueAvailable() && (!$parameter->isOptional() || $parameter->isVariadic())) {
            return null;
        }

        // Reflection would execute a new initializer while reading its value.
        $expression = strstr((string)$parameter, ' = ');
        $objectInitializer = $expression !== false && (str_starts_with($expression, ' = new \\')
            || (str_starts_with($expression, ' = [') && preg_match('/[\[>,]\s*new \\\\/', $expression)));
        $message = "Cannot mock {$this->className}::{$parameter->getDeclaringFunction()->getName()}() "
            . "with the default for parameter " . '$' . $parameter->getName() . ".";

        if (!$parameter->isDefaultValueAvailable() || $objectInitializer) {
            if (!$render) {
                return null;
            }
            throw new InvalidArgumentException($message);
        }

        try {
            $default = $parameter->getDefaultValue();
        } catch (Throwable $exception) {
            throw new InvalidArgumentException($message, 0, $exception);
        }
        $this->validateParameterDefault($default, $message);
        return $default;
    }

    private function validateParameterDefault(mixed $value, string $message): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                $this->validateParameterDefault($item, $message);
            }
        } elseif ($value !== null && !is_scalar($value) && !$value instanceof UnitEnum) {
            throw new InvalidArgumentException($message);
        }
    }

    /**
     * Build method metadata from the original declaration for deferred validation.
     *
     * @return array{name: string, parameters: list<array{name: string, default: mixed, ...}>, ...}
     */
    public function getMethodInfoAsArray(ReflectionMethod $refMethod): array
    {
        $params = [];
        $render = !$refMethod->isFinal() && !$refMethod->isPrivate();
        foreach ($refMethod->getParameters() as $param) {
            $params[] = [
                'name'        => $param->getName(),
                'position'    => $param->getPosition(),
                'hasType'     => $param->hasType(),
                'type'        => $param->hasType() ? $param->getType()->__toString() : null,
                'isOptional'  => $param->isOptional(),
                'isVariadic'  => $param->isVariadic(),
                'isReference' => $param->isPassedByReference(),
                'hasDefault'  => $param->isDefaultValueAvailable(),
                'default'     => $this->readParameterDefault($param, $render),
            ];
        }

        return [
            'class'              => $refMethod->getDeclaringClass()->getName(),
            'name'               => $refMethod->getName(),
            'isStatic'           => $refMethod->isStatic(),
            'isPublic'           => $refMethod->isPublic(),
            'isPrivate'          => $refMethod->isPrivate(),
            'isProtected'        => $refMethod->isProtected(),
            'isAbstract'         => $refMethod->isAbstract(),
            'isFinal'            => $refMethod->isFinal(),
            'returnsReference'   => $refMethod->returnsReference(),
            'hasReturnType'      => $refMethod->hasReturnType(),
            'returnType'         => $refMethod->hasReturnType() ? $refMethod->getReturnType()->__toString() : null,
            'isConstructor'      => $refMethod->isConstructor(),
            'isDestructor'       => $refMethod->isDestructor(),
            'parameters'         => $params,
            'hasDocComment'      => $refMethod->getDocComment(),
            'startLine'          => $refMethod->getStartLine(),
            'endLine'            => $refMethod->getEndLine(),
            'fileName'           => $refMethod->getFileName(),
        ];
    }
}
