<?php

use MaplePHP\Blunder\Run;
use MaplePHP\Unitary\Expect;
use MaplePHP\Unitary\TestCase;
use MaplePHP\Unitary\Support\Router;
use MaplePHP\Unitary\Tests\CliFixture;

require_once __DIR__ . '/TestLib/CliFixture.php';
$withFixtures = \MaplePHP\Unitary\Tests\CliFixture::withFiles(...);
$runPhp = \MaplePHP\Unitary\Tests\CliFixture::runPhp(...);
$cli = dirname(__DIR__) . '/bin/unitary';

group('Route middleware follows the matched route on independent router copies', static function (TestCase $case) {
    $mapped = (new Router('run', []))->map(['test', 'run'], ['controller', 'index']);
    $first = $mapped->with('first');
    $second = $mapped->with('second');
    $fallback = (new Router('missing', []))->map('__404', ['controller', 'notFound'])->with('fallback');
    foreach ([[$mapped, [], true], [$first, ['first'], true], [$second, ['second'], true], [$fallback, ['fallback'], false]] as [$router, $expected, $matched]) {
        $middleware = null;
        $result = $router->dispatch(static function ($route, $args, $chain) use (&$middleware) {
            $middleware = $chain;
        });
        $case->expect([$result, $middleware])->isEqualTo([$matched, $expected])->validate();
    }
});

group('Application loads a custom route with its router and request data', static function (TestCase $case) use ($withFixtures, $runPhp) {
    $withFixtures([
        'probe.php' => <<<'PHP'
use MaplePHP\Unitary\Console\Application;
use MaplePHP\Unitary\Console\Controllers\HelpController;

require $argv[1];
class FixtureHelpController extends HelpController
{
    public function index(): void
    {
        $this->command->message('Custom route completed');
    }
}
(new Application())->withRouter(__DIR__ . '/routes.php')->boot([
    'argv' => [$argv[0], 'report', '--show=selected'],
    'dir' => __DIR__,
]);
PHP,
        'routes.php' => <<<'PHP'
use MaplePHP\Unitary\Support\Router;
use Psr\Http\Message\ServerRequestInterface;

if (!$router instanceof Router || !$request instanceof ServerRequestInterface ||
    $keyword !== 'report' || $args !== ['show' => 'selected'] || realpath($routerFile) !== __FILE__) {
    throw new RuntimeException('Unexpected custom route scope.');
}
return $router->map($keyword, [FixtureHelpController::class, 'index']);
PHP,
    ], static function (string $directory) use ($case, $runPhp) {
        [$exit, $stdout, $stderr] = $runPhp($directory, ['probe.php', dirname(__DIR__) . '/vendor/autoload.php']);
        $case->expect($exit)->isEqualTo(0)->validate($stderr);
        $case->expect(str_contains($stdout, 'Custom route completed'))->isTrue()->validate();
    });
});

group('Custom expectations receive new subjects through their overridden setter', static function (TestCase $case) {
    $expect = new class extends Expect {
        public function setValue(mixed $value): self
        {
            parent::setValue(is_string($value) ? trim($value) : $value);
            return $this;
        }
    };
    $case->expect($expect->against(' spaced ')->getValue())->isEqualTo('spaced')->validate();
    $item = new \MaplePHP\Unitary\TestUnit('consumer heading');
    $case->expect($expect->setTestFeed($item, [], 'feed heading')->getMessage())->isEqualTo('consumer heading')->validate();
});

group('Discovery matches test filenames and relative paths', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $pass = "group('discovered test', fn (\$case) => \$case->expect(true)->isTrue()->validate());";
    $sentinel = "throw new RuntimeException('unexpected test file');";
    $withFixtures([
        'unitary-reference/unitary-smoke.php' => $pass,
        'unitary-reference/src/helper.php' => $sentinel,
        'unitary-reference/vendor/dependency/unitary-vendor.php' => $sentinel,
        'unitary-reference/legacy/unitary-old.php' => $sentinel,
        'unitary-reference/archive/unitary-old.php' => $sentinel,
        'unitary-reference/tests/ExampleSpec.php' => $pass,
        'unitary-reference/tests/OtherSpec.php' => $pass,
        'unitary-reference/packages/module/tests/ModuleSpec.php' => $pass,
    ], static function ($directory) use ($case, $runPhp, $cli) {
        foreach ([
            [1, ['--exclude=legacy/, archive']],
            [1, ['--exclude=legacy,archive/']],
            [3, ['--discover-pattern=*Spec.php']],
            [2, ['--discover-pattern=tests/*Spec.php']],
            [3, ['--discover-pattern=tests/']],
            [2, ['--path=tests', '--discover-pattern=tests/']],
            [1, ['--path=tests/ExampleSpec.php']],
            [1, ['--path=tests/ExampleSpec.php', '--smart-search', '--discover-pattern=*Spec.php']],
            [1, ['--path=tests/ExampleSpec.php', '--smart-search', '--discover-pattern=tests/*Spec.php']],
        ] as [$count, $options]) {
            [$exit, $output, $stderr] = $runPhp("$directory/unitary-reference", [$cli, ...$options]);
            $case->expect($exit)->isEqualTo(0)->validate(implode(' ', $options) . $stderr);
            $case->expect(CliFixture::summary($output))->isEqualTo([$count, 0, 0, 0])->validate(implode(' ', $options));
        }
    });
});

group('Verbose discovery respects disabled test files', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures(['unitary-disabled.php' => <<<'PHP'
$unit = new MaplePHP\Unitary\Unit();
$unit->disableAllTest(true);
$unit->group('disabled', static function () { throw new LogicException('Disabled group ran.'); });
return $unit;
PHP], static function ($directory) use ($case, $runPhp, $cli) {
        [$exit, $stdout] = $runPhp($directory, [$cli, '--verbose']);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(CliFixture::summary($stdout))->isEqualTo([0, 0, 0, 0])->validate();
    });
});

group('Explicit group configuration and programmatic renderer streams', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $handler = new \MaplePHP\Unitary\Renders\SilentRender();
    $handler->getBody()->write('notes');
    $case->expect((string)$handler->getBody())->isEqualTo('notes')->validate();
    $withFixtures(['unitary-configured.php' => <<<'PHP'
use MaplePHP\Unitary\Config\TestConfig;
$select = TestConfig::make()->withName('choice');
$test = static fn ($case) => $case->expect(true)->isTrue()->validate();
group('first', $test, $select->withSubject('explicit'));
group(TestConfig::make('second'), $test, $select);
PHP], static function ($directory) use ($case, $runPhp, $cli) {
        [$exit, $stdout] = $runPhp($directory, [$cli, '--show=choice']);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(CliFixture::summary($stdout))->isEqualTo([2, 0, 0, 0])->validate();
    });
});

group('Composer dependency directories are excluded from default discovery', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures([
        'unitary.config.php' => <<<'PHP'
$loader = new Composer\Autoload\ClassLoader(__DIR__ . '/lib-deps');
$loader->register();
return [];
PHP,
        'unitary-project.php' => "group('project', static fn (\$case) => \$case->expect(true)->isTrue()->validate());",
        'lib-deps/acme/package/unitary-fixture.php' => "throw new LogicException('Dependency tests must stay outside the scan.');",
    ], static function ($directory) use ($case, $runPhp, $cli) {
        [$exit, $output] = $runPhp($directory, [$cli]);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(CliFixture::summary($output))->isEqualTo([1, 0, 0, 0])->validate();
    });
});

group('Fail-fast continues past errors in skipped groups', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures(['unitary-skipped.php' => <<<'PHP'
group(MaplePHP\Unitary\Config\TestConfig::make('skip')->withSkip(), static function () {
    throw new RuntimeException('skip error');
});
group('after skip', static fn ($case) => $case->expect(true)->isTrue()->validate());
PHP], static function ($directory) use ($case, $runPhp, $cli) {
        [$exit, $output] = $runPhp($directory, [$cli, '--fail-fast']);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(str_contains($output, 'after skip') && str_contains($output, 'Errors: 0'))->isTrue()->validate();
    });
});

group('Smart search uses source-file anchors and stops at the project root', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $source = "throw new RuntimeException('source file must not execute');";
    $withFixtures([
        'workspace/unitary-outside.php' => $source,
        'workspace/empty/composer.json' => '{}',
        'workspace/empty/src/nested/Application.php' => $source,
        'workspace/empty-peer/README.txt' => '',
        'workspace/project/composer.json' => '{}',
        'workspace/project/src/Application.php' => $source,
        'workspace/project/src/README.txt' => '',
        'workspace/project/tests/unitary-nearest.php' => "group('nearest test', fn (\$case) => \$case->expect(true)->isTrue()->validate());",
    ], static function ($directory) use ($case, $runPhp, $cli) {
        foreach ([
            [0, "$directory/workspace/empty/src/nested", []],
            [0, "$directory/workspace/empty", ['--path=../empty-peer']],
            [1, "$directory/workspace/project/src", ['--path=Application.php']],
            [1, "$directory/workspace/project/src", ['--path=README.txt']],
        ] as [$count, $cwd, $options]) {
            [$exit, $output] = $runPhp($cwd, [$cli, '--smart-search', ...$options]);
            $case->expect($exit)->isEqualTo(0)->validate();
            $case->expect(CliFixture::summary($output))->isEqualTo([$count, 0, 0, 0])->validate();
        }
        [$exit, $output] = $runPhp("$directory/workspace/project/src", [$cli, '--path=README.txt']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(str_contains($output, 'must be a PHP file'))->isTrue()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, '--path=missing']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(str_contains($output, 'does not exist'))->isTrue()->validate();
    });
});

group('Framework assertions respect group and check boundaries', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures(['unitary-assertions.php' => <<<'PHP'
group('assertion state', function ($case) {
    $case->expect(true)->isTrue()->assert();
    $case->expect(false)->isTrue()->validate();
    $case->expect(true)->isTrue()->validate();
});
group('hard assertion', function ($case) {
    $case->expect(false)->isTrue()->assert('hard boundary');
    echo 'unreachable hard output';
});
group('soft assertion', function ($case) {
    $case->check(static function ($expect) {
        $expect->against(false)->isTrue()->assert('soft boundary');
        echo 'unreachable soft output';
    });
    echo 'continued group output';
    $case->expect(true)->isTrue()->validate();
});
PHP], static function ($directory) use ($case, $runPhp, $cli) {
        foreach ([1, -1] as $assertions) {
            [$exit, $output, $stderr] = $runPhp($directory, ['-d', "zend.assertions=$assertions", $cli]);
            $case->expect($exit)->isEqualTo(1)->validate("Exit with zend.assertions=$assertions");
            $case->expect($stderr)->isEqualTo('')->validate();
            $case->expect(CliFixture::summary($output))->isEqualTo([6, 3, 0, 0])->validate();
            $case->expect(str_contains($output, 'soft boundary') && str_contains($output, 'continued group output'))->isTrue()->validate();
            $case->expect(str_contains($output, 'unreachable'))->isFalse()->validate();
        }
    });
});

group('The CLI counts each outcome and reports errors through filters', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures([
        'unitary-matrix.php' => <<<'PHP'
group('quiet pass', function ($case) { $case->expect(true)->isTrue()->validate(); });
group('mixed outcomes', function ($case) {
    $case->check(fn ($expect) => $expect->isNull(), 'missing against');
    $case->check(fn ($expect) => $expect->against(null)->isNull(), 'explicit null');
    $case->check(fn () => throw new RuntimeException('check exception'), 'named check');
    $case->expect(false)->isTrue()->validate('ordinary failure');
    throw new RuntimeException('callback exception');
});
group('native assertion', function () { assert(false, 'native assertion detail'); });
group('deferred work', function ($case) {
    $case->deferValidation(fn () => throw new LogicException('first deferred exception'));
    $case->defer(fn () => throw new RuntimeException('second deferred exception'));
    $case->defer(function () use ($case) { $case->expect(true)->isTrue()->validate(); });
});
PHP,
        'unitary-selection.php' => <<<'PHP'
use MaplePHP\Unitary\Config\TestConfig;

group(TestConfig::make('selected skip')->withName('chosen')->withSkip(), function ($case) {
    echo 'selected skip output';
    $case->expect(false)->isTrue()->validate();
});
group('unselected group', function () { echo 'unexpected unselected output'; });
PHP,
        'unitary-load-error.php' => "throw new RuntimeException('file load diagnostic');",
        'unitary-disabled.php' => <<<'PHP'
$unit = new MaplePHP\Unitary\Unit();
$unit->group('disabled group', function () { echo 'unexpected disabled output'; });
$unit->disableAllTest(true);
return $unit;
PHP,
    ], static function ($directory) use ($case, $runPhp, $cli) {
        [$exit, $output] = $runPhp($directory, ['-d', 'zend.assertions=1', $cli, '--errors-only', '--path=unitary-matrix.php']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(CliFixture::summary($output))->isEqualTo([10, 2, 5, 0])->validate();
        $output = CliFixture::plainText($output);
        $case->expect(str_contains($output, 'quiet pass'))->isFalse()->validate();
        foreach (['Error: named check', 'Failure: ordinary failure', 'native assertion detail', 'first deferred exception', 'second deferred exception'] as $marker) {
            $case->expect(str_contains($output, $marker))->isTrue()->validate($marker);
        }
        [$exit, $output] = $runPhp($directory, [$cli, '--show=chosen', '--errors-only']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(CliFixture::summary($output))->isEqualTo([2, 0, 1, 1])->validate();
        $case->expect(str_contains($output, 'selected skip output') && str_contains($output, 'file load diagnostic'))->isTrue()->validate();
        $case->expect(str_contains($output, 'unexpected unselected output'))->isFalse()->validate();

        [$exit, $output] = $runPhp($directory, [$cli, '--path=unitary-disabled.php']);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(str_contains($output, 'unexpected disabled output'))->isFalse()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, 'coverage', '--help']);
        $case->expect($exit === 0 && str_contains($output, 'Code Coverage Help'))->isTrue()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, '--help']);
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect(str_contains($output, 'Unitary Help') && !str_contains($output, 'file load diagnostic'))->isTrue()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, '--unknown-option']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(str_contains($output, '--unknown-option') && !str_contains($output, 'file load diagnostic'))->isTrue()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, '--locale=invalid@@']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(str_contains($output, 'Invalid locale') && !str_contains($output, 'file load diagnostic'))->isTrue()->validate();
        [$exit, $output] = $runPhp($directory, [$cli, 'unknown-command']);
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect(str_contains($output, 'Unknown command'))->isTrue()->validate();
    });
});

group('A suppressed PHP notice preserves a passing command status', static function (TestCase $case) use ($withFixtures, $runPhp, $cli) {
    $withFixtures(['unitary-notice.php' => <<<'PHP'
group('handled notice', function ($case) {
    @trigger_error('local diagnostic', E_USER_NOTICE);
    $case->expect(true)->isTrue()->validate();
});
PHP], static function ($directory) use ($case, $runPhp, $cli) {
        [$status, $output] = $runPhp($directory, [$cli, '--path=unitary-notice.php']);
        $case->expect($status === 0 && str_contains($output, 'Tests: 1'))->isTrue()->validate();
    });
});

group('The CLI middleware retains the last PHP diagnostic when Blunder can ignore it at shutdown', static function (TestCase $case) use ($withFixtures, $runPhp) {
    $withFixtures(['probe.php' => <<<'PHP'
use MaplePHP\Blunder\HttpMessaging;
use MaplePHP\Http\Response;
use MaplePHP\Http\Stream;
use MaplePHP\Unitary\Console\Middlewares\CliInitMiddleware;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

require $argv[1];
$handler = new class implements RequestHandlerInterface {
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        @trigger_error('local diagnostic', E_USER_NOTICE);
        return new Response(new Stream(Stream::TEMP), status: 0);
    }
};
$response = (new CliInitMiddleware())->process((new HttpMessaging())->request(), $handler);
echo json_encode([$response->getStatusCode(), error_get_last()['message'] ?? null], JSON_THROW_ON_ERROR);
PHP], static function (string $directory) use ($case, $runPhp) {
        [$exit, $stdout, $stderr] = $runPhp($directory, ['probe.php', dirname(__DIR__) . '/vendor/autoload.php']);
        $lastMessage = method_exists(Run::class, 'register') ? 'local diagnostic' : null;
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
        $case->expect(json_decode($stdout, true, flags: JSON_THROW_ON_ERROR))->isEqualTo([200, $lastMessage])->validate();
    });
});

group('Throwable checks evaluate each explicit input once', static function (TestCase $case) {
    $calls = 0;
    $operation = static function () use (&$calls): void {
        if (++$calls > 1) {
            throw new LogicException('second input', 7);
        }
    };
    $expect = Expect::value($operation);
    $expect->hasThrowableCode(0)->hasThrowableMessage('');
    $case->expect(count($expect->getError()))->isEqualTo(2)->validate();
    $case->expect($calls)->isEqualTo(1)->validate();
    $expect->against($operation)->isThrowable(LogicException::class)->hasThrowableCode(7)->hasThrowableMessage('second input');
    $case->expect(count($expect->getError()))->isEqualTo(2)->validate();
    $case->expect($calls)->isEqualTo(2)->validate();
});

group('Discovery restores active context and protects caller output buffers', static function (TestCase $case) use ($withFixtures, $runPhp) {
    $withFixtures([
        'unitary-inner.php' => "group('inner failure', fn (\$case) => \$case->expect(false)->isTrue()->validate());",
        'unitary-outer.php' => <<<'PHP'
use MaplePHP\Unitary\Discovery\TestDiscovery;

$outer = TestDiscovery::getUnitaryInst();
$nested = new TestDiscovery();
$nested->executeAll(__DIR__ . '/unitary-inner.php', false, $GLOBALS['unitFactory']);
if (TestDiscovery::getUnitaryInst() !== $outer || $nested->getExitCode() !== 1) {
    throw new RuntimeException('Nested discovery did not preserve the outer context.');
}
group('outer pass', function ($case) {
    echo 'group output ';
    ob_start();
    echo 'nested output';
    $case->expect(true)->isTrue()->validate();
});
PHP,
        'probe.php' => <<<'PHP'
use MaplePHP\Unitary\Discovery\TestDiscovery;
use MaplePHP\Unitary\Renders\SilentRender;
use MaplePHP\Unitary\TestCase;
use MaplePHP\Unitary\Unit;
use Psr\Http\Message\StreamInterface;

require $argv[1];
$renderer = new class extends SilentRender {
    protected TestCase $case;
    protected StreamInterface $body;

    public function __construct(public string $notes = '')
    {
    }

    public function outputBuffer(string $addToOutput = ''): string
    {
        // A custom renderer written against the original interface may still pop its buffer.
        return parent::outputBuffer(ob_get_clean() . $addToOutput);
    }

    public function buildNotes(): void
    {
        $this->notes = $this->outputBuffer;
    }
};
$body = (new Unit($renderer))->getBody();
$body->write('custom renderer body');
if ($renderer->getBody() !== $body || (string)$body !== 'custom renderer body') {
    throw new RuntimeException('The custom renderer did not retain its body stream.');
}
$GLOBALS['unitFactory'] = fn ($file) => (new Unit($renderer))->setFile($file);
$discovery = new TestDiscovery();
ob_start();
echo 'caller contents';
$level = ob_get_level();
(new Unit($renderer))->execute();
$discovery->executeAll(__DIR__ . '/unitary-inner.php', false, $GLOBALS['unitFactory']);
if ($discovery->getExitCode() !== 1 || Unit::getTotalFailed() !== 1) {
    exit(2);
}
$discovery->executeAll(__DIR__ . '/unitary-outer.php', false, $GLOBALS['unitFactory']);
if ($discovery->getExitCode() !== 0 || Unit::getTotalTests() !== 1 || TestDiscovery::getUnitaryInst() !== null) {
    exit(3);
}
if ($renderer->notes !== 'group output nested output') {
    exit(4);
}
$unit = (new Unit($renderer))->setFailFast(true);
$unit->group('fail fast', function () {
    ob_start();
    echo 'discarded debugging';
    throw new RuntimeException('stop');
});
try {
    $unit->execute();
    exit(5);
} catch (RuntimeException $exception) {
    if ($exception->getMessage() !== 'stop') {
        throw $exception;
    }
}
if (ob_get_level() !== $level || ob_get_clean() !== 'caller contents') {
    exit(6);
}
PHP,
    ], static function ($directory) use ($case, $runPhp) {
        [$exit, $output, $stderr] = $runPhp($directory, ['probe.php', dirname(__DIR__) . '/vendor/autoload.php']);
        $case->expect($exit)->isEqualTo(0)->validate($output . $stderr);
    });
});

if (class_exists(XMLWriter::class) && function_exists('simplexml_load_string')) {
    $readReport = static function (TestCase $case, string $output, array $expected): SimpleXMLElement {
        $report = simplexml_load_string($output, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($report === false || $report->getName() !== 'testsuites') {
            throw new RuntimeException('Expected a JUnit document on stdout.');
        }

        $total = ['tests' => 0, 'failures' => 0, 'errors' => 0, 'skipped' => 0];
        foreach ($report->testsuite as $suite) {
            $count = ['tests' => count($suite->testcase)];
            foreach (['failures' => 'failure', 'errors' => 'error', 'skipped' => 'skipped'] as $attribute => $tag) {
                $count[$attribute] = count($suite->xpath("testcase/$tag"));
            }
            foreach ($count as $attribute => $value) {
                $case->expect((int)$suite[$attribute])->isEqualTo($value)->validate((string)$suite['name'] . ' ' . $attribute);
                $total[$attribute] += $value;
            }
        }
        $case->expect(array_values($total))->isEqualTo($expected)->validate();
        $case->expect(array_map(fn ($key) => (int)$report[$key], array_keys($total)))->isEqualTo($expected)->validate();
        return $report;
    };

    group('JUnit reports each testcase status and keeps stdout parseable', static function (TestCase $case) use ($withFixtures, $runPhp, $cli, $readReport) {
        $withFixtures([
            'unitary-matrix.php' => <<<'PHP_FIXTURE'
use MaplePHP\Unitary\Config\TestConfig;

echo "load notes <raw> ]]> &";
group(TestConfig::make('explicit subject')->withName('named "suite" & CI'), function ($case) {
    echo "group notes <raw> ]]> &";
    usleep(5000);
    $case->expect(true)->isTrue()->validate('passed "<case>" &');
    $case->expect('text')->isInt()->isBool()->validate("two failed rules ]]> & <bad>\0\x01\xFF");
    assert(false, 'own native assertion ]]> & <detail>');
});
group('quiet passing group', fn ($case) => $case->expect(true)->isTrue()->validate());
group('hard assertion', function ($case) {
    $case->expect(false)->isTrue()->assert('hard assertion detail');
    echo 'unexpected hard assertion output';
});
group('soft assertion', function ($case) {
    $case->check(function ($expect) {
        $expect->against(false)->isTrue()->assert('soft assertion detail');
        echo 'unexpected soft assertion output';
    });
    $case->expect(true)->isTrue()->validate('continues after soft assertion');
});
group('exception outcomes', function ($case) {
    $case->check(fn () => throw new LogicException('check exception detail'));
    throw new RuntimeException("group exception ]]> & <detail>\x0B\xFF");
});
group('deferred work', fn ($case) => $case->defer(fn () => throw new LogicException('deferred exception detail')));
group(TestConfig::make('empty skipped group')->withName('skip-selected')->withSkip(), function () {});
PHP_FIXTURE,
            'unitary-load-error.php' => "throw new RuntimeException('file load diagnostic ]]> & <detail>');",
        ], static function (string $directory) use ($case, $runPhp, $cli, $readReport) {
            [$exit, $stdout, $stderr] = $runPhp($directory, [
                '-d', 'zend.assertions=1', $cli, '--type=junit', '--errors-only'
            ]);
            $case->expect($exit)->isEqualTo(1)->validate();
            $report = $readReport($case, $stdout, [12, 4, 4, 1]);
            $suite = $report->xpath('testsuite[@name=\'named "suite" & CI\']')[0];
            $case->expect((string)$suite->testcase[0]['name'])->isEqualTo('passed "<case>" &')->validate();
            $case->expect((float)$suite['time'] > 0 && (float)$suite->testcase[0]['time'] < (float)$suite['time'])->isTrue()->validate();
            $failed = $suite->testcase[1]->failure;
            $case->expect((string)$failed['message'])->isEqualTo("two failed rules ]]> & <bad>\u{FFFD}\u{FFFD}\u{FFFD}")->validate();
            $case->expect(str_contains((string)$failed, 'isInt') && str_contains((string)$failed, 'isBool'))->isTrue()->validate();
            $case->expect((string)$suite->testcase[2]->failure['message'])->isEqualTo('own native assertion ]]> & <detail>')->validate();
            $case->expect((string)$suite->testcase[2]->failure['type'])->isEqualTo(AssertionError::class)->validate();
            $case->expect(str_contains($stderr, 'load notes <raw> ]]> &') && str_contains($stderr, 'group notes <raw> ]]> &'))->isTrue()->validate();
            $case->expect(str_contains($stderr, 'unexpected'))->isFalse()->validate();

            foreach ([
                'hard assertion' => 'hard assertion detail',
                'soft assertion' => 'soft assertion detail',
            ] as $name => $message) {
                $failure = $report->xpath("testsuite[@name='$name']/testcase/failure")[0];
                $case->expect((string)$failure['message'])->isEqualTo($message)->validate();
            }
            $errors = $report->xpath('testsuite[@name="exception outcomes"]/testcase/error');
            $case->expect(array_map(fn ($error) => (string)$error['message'], $errors))->isEqualTo([
                'check exception detail', "group exception ]]> & <detail>\u{FFFD}\u{FFFD}"
            ])->validate();
            $case->expect(str_contains((string)$errors[1], 'unitary-matrix.php:') && str_contains((string)$errors[1], '#0'))->isTrue()->validate();
            $case->expect((string)$report->xpath('testsuite[@name="deferred work"]/testcase/error')[0]['message'])
                ->isEqualTo('deferred exception detail')->validate();

            [$exit, $stdout] = $runPhp($directory, [$cli, '--type=xml', '--show=skip-selected'], "$directory/report.xml");
            $case->expect($exit)->isEqualTo(1)->validate();
            $filtered = $readReport($case, $stdout, [2, 0, 1, 1]);
            $case->expect((string)$filtered->xpath('.//error')[0]['message'])->isEqualTo('file load diagnostic ]]> & <detail>')->validate();
            $case->expect(count($filtered->xpath('testsuite[@name="skip-selected"]/testcase/skipped')))->isEqualTo(1)->validate();
        });
    });

    group('JUnit keeps stdout clean when PHP raises a warning', static function (TestCase $case) use ($withFixtures, $runPhp, $cli, $readReport) {
        $withFixtures(['unitary-warning.php' => <<<'PHP_FIXTURE'
group('PHP warning', function () {
    echo 'before warning <output>';
    try {
        file_get_contents(__DIR__ . '/missing.txt');
    } catch (\MaplePHP\Blunder\Exceptions\BlunderErrorException $exception) {
        echo $exception->getPrettyMessage() === $exception->getMessage() ? 'legacy warning handler' : 'native Blunder warning handler';
        throw $exception;
    }
});
group('passing group', function ($case) {
    echo 'after warning <output>';
    $case->expect(true)->isTrue()->validate();
});
PHP_FIXTURE
        ], static function (string $directory) use ($case, $runPhp, $cli, $readReport) {
            [$exit, $stdout, $stderr] = $runPhp($directory, [$cli, '--type=junit']);
            $case->expect($exit)->isEqualTo(1)->validate();
            $report = $readReport($case, $stdout, [2, 0, 1, 0]);
            $error = $report->xpath('testsuite[@name="PHP warning"]/testcase/error')[0];
            $case->expect(str_contains((string)$error['message'], 'missing.txt'))->isTrue()->validate();
            $case->expect(str_contains((string)$error, 'unitary-warning.php:5'))->isTrue()->validate();
            $case->expect(str_contains($stderr, 'before warning <output>') && str_contains($stderr, 'after warning <output>'))->isTrue()->validate();
            $handler = method_exists(Run::class, 'register') ? 'native Blunder warning handler' : 'legacy warning handler';
            $case->expect(str_contains($stderr, $handler))->isTrue()->validate($handler);
        });
    });

    group('JUnit keeps completed results when discovery or execution stops early', static function (TestCase $case) use ($withFixtures, $runPhp, $cli, $readReport) {
        $withFixtures(['unitary-stop.php' => <<<'PHP_FIXTURE'
use MaplePHP\Unitary\Config\TestConfig;

group('completed', fn ($case) => $case->expect(true)->isTrue()->validate());
group('stop', function ($case) {
    $case->expect(true)->isTrue()->validate('completed before throw');
    $case->check(fn () => throw new RuntimeException('fail-fast exception'), 'interrupted check');
});
group('unreached', function () { echo 'unexpected group output'; });
group(TestConfig::make()->withName('deferred-stop'), function ($case) {
    $case->expect(true)->isTrue()->validate('completed before deferred work');
    $case->defer(fn () => throw new RuntimeException('deferred fail-fast exception'));
    $case->defer(function () { throw new RuntimeException('unexpected deferred callback'); });
});
PHP_FIXTURE
        ], static function (string $directory) use ($case, $runPhp, $cli, $readReport) {
            foreach ([
                [['--path=unitary-stop.php'], [3, 0, 1, 0], 'fail-fast exception'],
                [['--path=unitary-stop.php', '--show=deferred-stop'], [2, 0, 1, 0], 'deferred fail-fast exception'],
                [['--path=missing'], [1, 0, 1, 0], 'does not exist'],
            ] as [$options, $counts, $message]) {
                [$exit, $stdout, $stderr] = $runPhp($directory, [$cli, '--type=junit', '--fail-fast', ...$options]);
                $case->expect($exit)->isEqualTo(1)->validate();
                $report = $readReport($case, $stdout, $counts);
                $case->expect(str_contains((string)$report->xpath('.//error')[0]['message'], $message))->isTrue()->validate();
                $case->expect(str_contains($stderr, $message) && !str_contains($stderr, 'unexpected'))->isTrue()->validate();
                if ($message === 'fail-fast exception') {
                    $testNames = $report->xpath('testsuite[@name="stop"]/testcase/@name');
                    $case->expect(array_map('strval', $testNames))->isEqualTo(['completed before throw', 'interrupted check'])->validate();
                }
            }
        });
    });
}
