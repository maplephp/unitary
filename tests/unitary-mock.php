<?php

require_once(__DIR__ . "/TestLib/Mailer.php");
require_once(__DIR__ . "/TestLib/MockTarget.php");
require_once(__DIR__ . "/TestLib/UserService.php");

use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\{Config\TestConfig, Expect, Mocker\MethodRegistry, Mocker\MockController, TestCase};
use TestLib\{
    Mailer,
    MockChildTarget,
    MockReferenceConstructor,
    MockReleasable,
    MockRequiredReturn,
    MockReturnObject,
    MockTarget,
    MockTargetWithNestedObjectDefault,
    MockTargetWithObjectDefault,
    MockThrowable
};
use TestLib\UserService;

$config = TestConfig::make()->withName("mocker");

group($config->withSubject("Wrapper"), function (TestCase $case) {

    $mailer = $case->wrap("TestLib\Mailer");

    $mailer->add("double", static fn (int $number): int => $number * 2);
    $case->expect($mailer->double(3))->isEqualTo(6)->validate();
    $clock = new \DateTimeImmutable("2000-01-01T00:00:00Z");
    $mailer->add("year", $clock->format(...));
    $case->expect($mailer->year("Y"))->isEqualTo("2000")->validate();

    $mailer->this("setFromEmail", "sender@example.com");
    $case->expect($mailer->this("getFromEmail"))->isEqualTo("sender@example.com")->validate();

    $mailer->override("sendEmail", fn(string $email) => "email:{$email}");

    $mailer->add("sendEmail2", function(string $email) use ($mailer) {

        // the method "isValidEmail" is from the original TestLib\Mailer class
        if(!$this->isValidEmail($email)) {
            return false;
        }
        // the method "this" and "sendEmail" the override method above
        return "chained:" . $mailer->this("sendEmail", $email);
    });

    $case->expect($mailer->sendEmail("john@gmail.com"))
        ->isEqualTo("email:john@gmail.com")
        ->validate();

    $case->expect($mailer->sendEmail2("jane@gmail.com"))
        ->isEqualTo("chained:email:jane@gmail.com")
        ->validate();
});

group($config->withSubject("Wrapper2"), function (TestCase $case) {


    $mailer = $case->mock(Mailer::class, function(MethodRegistry $method) {

        // Wrap the mocked method "sendEmail" with new functionality "BUT" with access to
        // the original Mailer class instance
        $method->method("sendEmail")->wrap(function($email) {
            if(!$this->isValidEmail($email)) {
                return "FAILED";
            }
            return "email:{$email}";
        });

        // Tell the mocked "isValidEmail" method to return a specific value
        $method->method("isValidEmail")->willReturn(true);
        // Keep the original method functionality from the Mailer class
        $method->method("getFromEmail")->keepOriginal();
    });

    $case->expect($mailer->sendEmail("john@gmail.com"))
        ->isEqualTo("email:john@gmail.com")
        ->validate();

    $case->expect($mailer->isValidEmail("mocked"))
        ->isTrue()
        ->validate();
});

group($config->withSubject("Can not mock final or private"), function(TestCase $case) {

    $user = $case->mock(UserService::class, function(MethodRegistry $method) {
        $method->method("getUserRole")->willReturn("admin")->called(1);
        $method->method("getUserType")->isFinal()->willReturn("admin");
    });

    // You cannot mock final with data (should return a warning)
    $case->validate($user->getUserType(), function(Expect $expect) {
        $expect->isEqualTo("guest");
    });

    // You can of course mock regular methods with data
    $case->validate($user->getUserRole(), function(Expect $expect) {
        $expect->isEqualTo("admin");
    });

});

group($config->withSubject("Validating all mocker methods"), function (TestCase $case) {

    $mail = $case->mock(Mailer::class, function (MethodRegistry $method) {
        $method->method("addFromEmail")
            ->withArguments("john.doe@gmail.com", "John Doe")
            ->withArgumentsForCalls(["john.doe@gmail.com", "John Doe"], ["jane.doe@gmail.com", "Jane Doe"])
            ->willThrowOnce(new InvalidArgumentException("Lorem ipsum"))
            ->called(2);

        $method->method("addBCC")
            ->isPublic()
            ->hasDocComment()
            ->hasParams()
            ->paramHasType(0)
            ->paramIsType(0, "string")
            ->paramHasDefault(1, "Daniel")
            ->paramIsOptional(1)
            ->paramIsReference(2)
            ->called(0);
    });

    $case->check(function(Expect $inst) use($mail) {
        $inst->expect(fn() => $mail->addFromEmail("john.doe@gmail.com", "John Doe"))->isThrowable(InvalidArgumentException::class);
    });

    $mail->addFromEmail("jane.doe@gmail.com", "Jane Doe");

    $case->error("Test all exception validations")
        ->validate(fn() => throw new ErrorException("Lorem ipsum", 1, 1, "example.php", 22), function(Expect $inst) {
            $inst->isThrowable(ErrorException::class);
            $inst->hasThrowableMessage("Lorem ipsum");
            $inst->hasThrowableSeverity(1);
            $inst->hasThrowableCode(1);
            $inst->hasThrowableFile("example.php");
            $inst->hasThrowableLine(22);
        });

    $case->validate(fn() => throw new TypeError("Lorem ipsum"), function(Expect $inst) {
        $inst->isThrowable(TypeError::class);
    });

    $case->validate(fn() => throw new TypeError("Lorem ipsum"), function(Expect $inst) {
        $inst->isThrowable(function(Expect $inst) {
            $inst->isClass(TypeError::class);
        });
    });
});

group($config->withSubject("Mocking PSR Stream"), function (TestCase $case) {

    $stream = $case->mock(Stream::class, function (MethodRegistry $method) {
        $method->method("getContents")
            ->willReturn('HelloWorld', 'HelloWorld2')
            ->calledAtLeast(1);
    });
    $response = new Response($stream);

    $case->validate($response->getBody()->getContents(), function(Expect $inst) {
        $inst->hasResponse();
        $inst->isEqualTo('HelloWorld');
        $inst->notIsEqualTo('HelloWorldNot');
    });

    $case->validate($response->getBody()->getContents(), function(Expect $inst) {
        $inst->isEqualTo('HelloWorld2');
    });
});


group($config->withSubject("Test partial mocking"), function (TestCase $case) {
    $mail = $case->mock(Mailer::class, function (MethodRegistry $method) {
        $method->method("send")->keepOriginal()->called(1);
        $method->method("isValidEmail")->keepOriginal()->called(1);
        $method->method("sendEmail")->keepOriginal()->called(1);
    });

    $case->validate(fn() => $mail->send(), function(Expect $inst) {
        $inst->hasThrowableMessage("Invalid email");
    });
});


group($config->withSubject("Test immutable PSR Response mocking and default mock values"), function (TestCase $case) {

    // Quickly mock the Stream class
    $stream = $case->mock(Stream::class, function (MethodRegistry $method) {
        $method->method("getContents")
            ->willReturn('{"test":"test"}')
            ->calledAtLeast(1);

        $method->method("fopen")->isPrivate();
    });
    // Mock with configuration
    //
    // Notice: this will handle TestCase as immutable, and because of this
    // the new instance of TestCase must be return to the group callable below
    //
    // By passing the mocked Stream class to the Response constructor, we
    // will actually also test that the argument has the right data type
    $case = $case->withMock(Response::class, [$stream]);

    // We can override all "default" mocking values tide to TestCase Instance
    $case->getMocker()
        ->mockDataType("string", "myCustomMockStringValue")
        ->mockDataType("array", ["myCustomMockArrayItem"])
        ->mockDataType("int", 200, "getStatusCode");

    $response = $case->buildMock(function (MethodRegistry $method) use($stream) {
        $method->method("getBody")->willReturn($stream);
    });

    $case->validate($response->getBody()->getContents(), function(Expect $inst) {
        $inst->isString();
        $inst->isJson();
    });

    $case->validate($response->getStatusCode(), function(Expect $inst) {
        // Overriding the default making it a 200 integer
        $inst->isHttpSuccess();
    });

    $case->validate($response->getHeader("lorem"), function(Expect $inst) {
        // Overriding the default the array would be ['item1', 'item2', 'item3']
        $inst->isInArray("myCustomMockArrayItem");
    });

    $case->validate($response->getProtocolVersion(), function(Expect $inst) {
        // MockedValue is the default value that the mocked class will return
        $inst->isEqualTo("myCustomMockStringValue");
    });

    $case->validate($response->getBody(), function(Expect $inst) {
        $inst->isInstanceOf(Stream::class);
    });

    // You need to return a new instance of TestCase for new mocking settings
    return $case;
});


group($config->withSubject("Mock returns are resolved lazily and retain identity"), function(TestCase $case) {
    $constructed = MockReturnObject::$constructed;
    $payload = new stdClass();
    $payload->self = $payload;
    $callback = static fn() => "provided callback";
    $exception = new RuntimeException('outer', 7, new LogicException('previous'));
    $required = new MockRequiredReturn(7);

    $case = $case->withMock(MockTarget::class);
    $case->getMocker()->mockDataType('object', $payload);
    $mock = $case->buildMock(function (MethodRegistry $method) use ($callback, $exception, $required) {
        $method->method('callback')->willReturn($callback);
        $method->method('configuredRequired')->willReturn($required);
        $method->method('nullable')->willReturn('first', null, 'third')->called(4);
        $method->method('objectDefault')->willThrowOnce($exception)->called(2);
        $method->method('state')->keepOriginal();
        $method->method('hidden')->isPrivate();
    });

    $case->expect(MockReturnObject::$constructed)->isEqualTo($constructed)->validate();
    $case->expect($mock->state() === null)->isTrue()->validate();
    $case->expect($mock->payload() === $payload)->isTrue()->validate();
    $case->expect($mock->callback() === $callback)->isTrue()->validate();
    $case->expect($mock->configuredRequired() === $required)->isTrue()->validate();
    $case->expect(($mock->callableDefault())())->isEqualTo('called')->validate();
    $case->expect(iterator_to_array($mock->iterableDefault()))->isEqualTo(['a', 'b'])->validate();
    $case->expect([$mock->nullable(), $mock->nullable(), $mock->nullable(), $mock->nullable()])
        ->isEqualTo(['first', null, 'third', 'first'])->validate();
    $case->expect($mock->nullableRequired() === null)->isTrue()->validate();
    $case->expect($mock->mixedDefault())->isEqualTo(123456)->validate();
    $case->validate(fn() => $mock->required(), fn(Expect $expect) => $expect->hasThrowableMessage(
        'Cannot supply a default return value for TestLib\MockTarget::required() (TestLib\MockRequiredReturn). Configure willReturn() or keepOriginal().'
    ));
    $case->validate(fn() => $mock->stop(), fn(Expect $expect) => $expect->isThrowable(BadMethodCallException::class));

    $caught = null;
    try {
        $mock->objectDefault();
    } catch (RuntimeException $error) {
        $caught = $error;
    }
    $case->expect($caught === $exception)->isTrue()->validate();
    $case->expect(MockReturnObject::$constructed)->isEqualTo($constructed)->validate();
    $case->expect($mock->objectDefault()->value)->isEqualTo(42)->validate();
    $case->expect(MockReturnObject::$constructed)->isEqualTo($constructed + 1)->validate();

    $case->validate(fn() => $case->buildMock(
        fn(MethodRegistry $method) => $method->method('callback')->willReturn(static fn() => false)
    ), fn(Expect $expect) => $expect->isThrowable(BadMethodCallException::class));
    $case->expect($mock->callback() === $callback)->isTrue()->validate();

    return $case;
});

group($config->withSubject("Mock method signatures preserve intersections and references"), function (TestCase $case) {
    $mock = $case->mock(MockTarget::class, function (MethodRegistry $method) {
        $method->method('__construct')->keepOriginal()->withArguments(24)->called(1);
        $method->method('takeReferences')->keepOriginal()->withArguments('initial', extra: 5)->called(1);
        $method->method('reference')->keepOriginal()->called(1);
        $method->method('state')->keepOriginal();
        $method->method('combination')->withArguments('value', 12)->called(2);
    }, [24]);

    $case->expect($mock->state())->isEqualTo(24)->validate();
    $case->expect($mock->fluent($mock) === $mock)->isTrue()->validate();
    $case->expect($mock->lateBound() === $mock)->isTrue()->validate();
    $case->expect($mock->combination('value', 12) === $mock)->isTrue()->validate();
    $case->expect($mock->combination() === $mock)->isTrue()->validate();

    $first = 'initial';
    $extra = 5;
    $case->expect($mock->takeReferences($first, extra: $extra))->isEqualTo(6)->validate();
    $case->expect($first)->isEqualTo('initial!')->validate();
    $case->expect($extra)->isEqualTo(6)->validate();

    $reference =& $mock->reference();
    $reference = 99;
    $case->expect($mock->state())->isEqualTo(99)->validate();

    $plainMock = $case->mock(MockTarget::class);
    $case->expect(get_class($plainMock::staticFactory()))->isEqualTo(get_class($plainMock))->validate();

    $constructed = MockReturnObject::$constructed;
    $child = $case->mock(MockChildTarget::class, function (MethodRegistry $method) {
        $method->method('__construct')->called(1);
        $method->method('state')->keepOriginal();
    });
    $case->expect($child->state() === null)->isTrue()->validate();
    $case->expect(MockReturnObject::$constructed)->isEqualTo($constructed)->validate();
});

group($config->withSubject("Mock constructors keep strict types, named arguments and references"), function (TestCase $case) {
    $case->validate(
        fn() => $case->mock(
            MockTarget::class,
            fn(MethodRegistry $methods) => $methods->method('__construct')->keepOriginal(),
            ['state' => '7']
        ),
        fn(Expect $expect) => $expect->isThrowable(TypeError::class)
    );

    $state = 7;
    $case->mock(MockReferenceConstructor::class, function (MethodRegistry $methods) {
        $methods->method('__construct')->keepOriginal()->called(1)->withArguments(7, 'abc');
    }, ['suffix' => 'abc', 'state' => &$state]);
    $case->expect($state)->isEqualTo(10)->validate();
});

group($config->withSubject("Explicit mock return sequences preserve references"), function (TestCase $case) {
    $mock = $case->mock(MockTarget::class, fn(MethodRegistry $methods) => $methods->method('reference')->willReturn(9, 14));

    $first =& $mock->reference();
    $case->expect($first)->isEqualTo(9)->validate();
    $first = 30;
    $case->expect($mock->reference())->isEqualTo(14)->validate();
    $case->expect($mock->reference())->isEqualTo(30)->validate();
});

group($config->withSubject("Unsupported mock targets and expectations report clear errors"), function (TestCase $case) {
    foreach ([MockReturnObject::class, MockThrowable::class, DateTimeInterface::class] as $class) {
        $case->validate(fn() => $case->mock($class), fn(Expect $expect) => $expect->isThrowable(InvalidArgumentException::class));
    }
    foreach ([
        fn(MethodRegistry $method) => $method->method('missing')->called(1),
        fn(MethodRegistry $method) => $method->method('hidden')->willReturn('replacement'),
        fn(MethodRegistry $method) => $method->method('fixed')->calledAtLeast(1),
        fn(MethodRegistry $method) => $method->method('stop')->willReturn(null),
    ] as $configure) {
        $case->validate(
            fn() => $case->mock(MockTarget::class, $configure),
            fn(Expect $expect) => $expect->isThrowable(BadMethodCallException::class)
        );
    }
    $case->validate(
        fn() => $case->mock(MockChildTarget::class, fn(MethodRegistry $method) => $method->method('hidden')->called(1)),
        fn(Expect $expect) => $expect->isThrowable(BadMethodCallException::class)
    );

    $constructed = MockReturnObject::$constructed;
    foreach ([MockTargetWithObjectDefault::class, MockTargetWithNestedObjectDefault::class] as $class) {
        $case->validate(fn() => $case->mock($class), fn(Expect $expect) => $expect->isThrowable(InvalidArgumentException::class));
    }
    $case->expect(MockReturnObject::$constructed)->isEqualTo($constructed)->validate();
});

group('Mock expectations distinguish missing arguments from supplied values', function (TestCase $case) {
    $probe = new TestCase();
    $recorder = $probe->mock(\TestLib\MockArgumentRecorder::class, static function (MethodRegistry $methods) {
        $methods->method('record')->withArguments(null, ['key' => [1, 2]], false);
    });
    $recorder->record(null, ['key' => [1, 2]], false);
    $probe->runDeferredValidations();
    $case->expect($probe->getFailedCount())->isEqualTo(0)->validate();

    $probe = new TestCase();
    $recorder = $probe->mock(\TestLib\MockArgumentRecorder::class, static function (MethodRegistry $methods) {
        $methods->method('record')->withArguments(null);
    });
    $recorder->record();
    $probe->runDeferredValidations();
    $case->expect($probe->getFailedCount())->isEqualTo(1)->validate();

    $probe = new TestCase();
    $probe->mock(\TestLib\MockTarget::class, function (MethodRegistry $methods) {
        $methods->method('combination')->paramHasDefault(0, null);
        $methods->method('fluent')->paramHasDefault(0, null);
        $methods->method('nullable')->paramsHasCount(1);
    });
    $probe->runDeferredValidations();
    $case->expect($probe->getFailedCount())->isEqualTo(2)->validate();
});

group('An interrupted mock group reports the case that was executing', function (TestCase $case) {
    $probe = new TestCase('assertion on an immutable case');
    $probe->bind(static function (TestCase $original) {
        $configured = $original->withMock(\stdClass::class);
        $configured->expect(true)->isTrue()->validate();
        $configured->expect(false)->isTrue()->assert();
        return $configured;
    });
    $result = $probe;
    $probe->dispatchTest($result);
    $case->expect([$result->getTotal(), $result->getFailedCount()])->isEqualTo([2, 1])->validate();

    $probe = new TestCase('exception on an immutable case');
    $probe->bind(static function (TestCase $original) {
        $configured = $original->withMock(\stdClass::class);
        $configured->expect(true)->isTrue()->validate();
        throw new RuntimeException('interrupted');
    });
    $result = $probe;
    $probe->dispatchTest($result);
    $case->expect([$result->getTotal(), $result->getErrors()])->isEqualTo([2, 1])->validate();
});

group('Mock release discards a single double and invalidates its calls', function (TestCase $case) {
    $probe = new TestCase();
    $result = new stdClass();
    $argument = new stdClass();
    $resultRef = WeakReference::create($result);
    $argumentRef = WeakReference::create($argument);

    $mock = $probe->mock(MockReleasable::class, static function (MethodRegistry $methods) use ($result) {
        $methods->method('record')->willReturn($result)->called(1);
        $methods->method('result')->willReturn('configured');
    });
    $other = $probe->mock(MockReleasable::class);
    $class = get_class($mock);
    $case->expect($mock->record($argument) === $result)->isTrue()->validate();
    $case->expect($class::result())->isEqualTo('configured')->validate();
    $probe->runDeferredValidations();
    $case->expect($probe->getFailedCount())->isEqualTo(0)->validate();
    unset($result, $argument);

    $case->expect($resultRef->get() !== null && $argumentRef->get() !== null)->isTrue()->validate();
    MockController::release($class);
    MockController::release($class);
    gc_collect_cycles();

    $case->expect($resultRef->get() === null && $argumentRef->get() === null)->isTrue()->validate();
    $case->expect(MockController::getData($class) === false)->isTrue()->validate();
    $case->expect(array_key_exists($class, (new MethodRegistry())->getAll()))->isFalse()->validate();
    $case->validate(fn() => $mock->record(new stdClass()), fn(Expect $expect) => $expect->isThrowable(BadMethodCallException::class));
    $case->validate(fn() => $class::result(), fn(Expect $expect) => $expect->hasThrowableMessage(
        "Mock data for {$class}::result() is unavailable. The mock may have been released."
    ));
    $case->expect($other::result())->isEqualTo('mockString')->validate();
});
