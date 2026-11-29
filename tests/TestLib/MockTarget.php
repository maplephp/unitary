<?php

namespace TestLib;

use Closure;
use RuntimeException;

interface MockLeft
{
}

interface MockRight
{
}

interface MockThrowable extends \Throwable
{
}

interface MockConstructor
{
    public function __construct(int $state);
}

class MockReferenceConstructor
{
    public function __construct(int &$state, string $suffix)
    {
        $state += strlen($suffix);
    }
}

final class MockReturnObject
{
    public static int $constructed = 0;

    public function __construct(public int $value = 42)
    {
        self::$constructed++;
    }
}

final class MockRequiredReturn
{
    public function __construct(public int $value)
    {
    }
}

class MockTarget implements MockLeft, MockRight
{
    private int $state;

    public function __construct(int $state)
    {
        $this->state = $state;
    }

    public function state(): ?int
    {
        return $this->state ?? null;
    }

    public function takeReferences(string &$first, int &...$others): int
    {
        $first .= '!';
        return ++$others['extra'];
    }

    public function &reference(): int
    {
        return $this->state;
    }

    public function combination((MockLeft&MockRight)|string|null $first = null, (MockLeft&MockRight)|int ...$more): MockLeft&MockRight
    {
        return $this;
    }

    public function fluent(self $other): self
    {
        return $other;
    }

    public function lateBound(): static
    {
        return $this;
    }

    public static function staticFactory(): static
    {
        return new static(1);
    }

    public function nullable(): ?string
    {
        return null;
    }

    public function required(): MockRequiredReturn
    {
        return new MockRequiredReturn(1);
    }

    public function configuredRequired(): MockRequiredReturn
    {
        return new MockRequiredReturn(1);
    }

    public function nullableRequired(): ?MockRequiredReturn
    {
        return null;
    }

    public function mixedDefault(): MockRequiredReturn|int
    {
        return 0;
    }

    public function objectDefault(): MockReturnObject
    {
        return new MockReturnObject();
    }

    public function payload(): object
    {
        return new \stdClass();
    }

    public function callback(): Closure
    {
        return static fn() => null;
    }

    public function callableDefault(): callable
    {
        return static fn() => null;
    }

    public function iterableDefault(): iterable
    {
        return [];
    }

    public function stop(): never
    {
        throw new RuntimeException();
    }

    private function hidden(): string
    {
        return 'private';
    }

    final public function fixed(): string
    {
        return 'final';
    }
}

class MockTargetWithObjectDefault
{
    public function run(?MockReturnObject $object = new MockReturnObject()): void
    {
    }
}

class MockTargetWithNestedObjectDefault
{
    public function run(array $objects = [new MockReturnObject()]): void
    {
    }
}

class MockChildTarget extends MockTarget implements MockConstructor
{
    final public function unused(MockReturnObject $object = new MockReturnObject()): void
    {
    }
}

class MockReleasable
{
    public function __destruct()
    {
    }

    public function record(object $argument): object
    {
        return $argument;
    }

    public static function result(): string
    {
        return 'original';
    }
}

interface MockArgumentRecorder
{
    public function record(mixed ...$values): void;
}
