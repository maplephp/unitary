<?php

use MaplePHP\Unitary\TestCase;
use MaplePHP\Unitary\Tests\CliFixture;

require_once __DIR__ . '/TestLib/CliFixture.php';

$manifest = '{"name":"fixture/project"}';
$lock = '{"packages":[{"name":"fixture/library","version":"v1.4.0"}],'
    . '"packages-dev":[{"name":"fixture/dev-tool","version":"dev-main"}]}';

$fakeClient = <<<'CLIENT'
namespace MaplePHP\Http;

use MaplePHP\Http\Exceptions\NetworkException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class Client
{
    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        parse_str($request->getUri()->getQuery(), $query);
        $directory = sys_get_temp_dir();
        file_put_contents("$directory/requests.log", json_encode($query['packages']) . PHP_EOL, FILE_APPEND);
        $reply = json_decode(file_get_contents("$directory/reply.json"), true, 512, JSON_THROW_ON_ERROR);
        if (isset($reply['networkError'])) {
            throw new NetworkException($reply['networkError']);
        }
        $body = new Stream(Stream::TEMP);
        $body->write($reply['body']);
        $body->rewind();
        return (new Response($body))->withStatus($reply['status'] ?? 200);
    }
}
CLIENT;

$runAudit = static function (string $directory, string $workingDirectory, string $type): array {
    return CliFixture::runPhp($workingDirectory, [
        '-d', "auto_prepend_file=$directory/client.php",
        '-d', "sys_temp_dir=$directory",
        dirname(__DIR__) . '/bin/unitary', 'audit', "--type=$type",
    ]);
};

group('Audit uses the nearest Composer project and validates the lockfile', static function (TestCase $case) use (
    $manifest, $lock, $fakeClient, $runAudit
) {
    CliFixture::withFiles([
        'composer.json' => $manifest,
        'composer.lock' => $lock,
        'client.php' => $fakeClient,
        'app/nested/placeholder' => '',
        'app/unitary.config.php' => 'return [];',
        'missing/composer.json' => $manifest,
        'missing/nested/placeholder' => '',
        'invalid/composer.json' => $manifest,
        'invalid/composer.lock' => '{}',
    ], static function (string $directory) use ($case, $runAudit) {
        [$exit, $stdout, $stderr] = $runAudit($directory, "$directory/app/nested", 'dependencies');
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
        $case->expect($stdout)->contains('fixture/library')->contains('v1.4.0')
            ->contains('fixture/dev-tool')->contains('dev-main')
            ->contains('Total packages:')->validate();
        [$exit, $stdout, $stderr] = $runAudit($directory, "$directory/missing/nested", 'security');
        $case->expect([$exit, $stderr])->isEqualTo([2, ''])->validate();
        $case->expect($stdout)->contains('Could not locate composer.lock')->validate();

        foreach ([
            '{}',
            '{',
            '{"packages":{}}',
            '{"packages":[],"packages-dev":null}',
            '{"packages":[{"name":"fixture/invalid"}]}',
            '{"packages":[{"name":"fixture/invalid","version":"*"}]}',
        ] as $invalid) {
            file_put_contents("$directory/invalid/composer.lock", $invalid);
            [$exit, $stdout, $stderr] = $runAudit($directory, "$directory/invalid", 'dependencies');
            $case->expect([$exit, $stderr])->isEqualTo([2, ''])->validate();
            $case->expect($stdout)->contains('Invalid composer.lock')->validate();
        }
        file_put_contents("$directory/invalid/composer.lock", '{"packages":[],"packages-dev":[]}');
        [$exit, $stdout, $stderr] = $runAudit($directory, "$directory/invalid", 'security');
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
        $case->expect($stdout)->contains('No matching advisories')->validate();
        $case->expect(is_file("$directory/requests.log"))->isFalse()->validate();
    });
});

group('Audit displays each matching advisory once and expires validated data', static function (TestCase $case) use (
    $manifest, $lock, $fakeClient, $runAudit
) {
    $advisories = json_encode(['advisories' => [
        'fixture/library' => [
            ['advisoryId' => 'fixture-overlap', 'title' => 'Matching disjunction',
                'severity' => 'critical', 'affectedVersions' => '>=1.0 <2.0 || ^1.4 | <1.5'],
            ['advisoryId' => 'fixture-missing-severity', 'title' => 'Missing severity', 'affectedVersions' => '^1.4'],
            ['advisoryId' => 'fixture-new-severity', 'title' => 'Unrecognized severity',
                'severity' => 'unrecognized', 'affectedVersions' => '^1.4'],
            ['advisoryId' => 'fixture-unaffected', 'title' => 'Unaffected version',
                'severity' => 'high', 'affectedVersions' => '^2.0'],
        ],
    ]], JSON_THROW_ON_ERROR);
    CliFixture::withFiles([
        'composer.json' => $manifest,
        'composer.lock' => $lock,
        'other/composer.json' => $manifest,
        'other/composer.lock' => $lock,
        'client.php' => $fakeClient,
        'reply.json' => json_encode(['body' => $advisories], JSON_THROW_ON_ERROR),
    ], static function (string $directory) use ($case, $lock, $runAudit) {
        [$exit, $stdout, $stderr] = $runAudit($directory, $directory, 'security');
        $case->expect([$exit, $stderr])->isEqualTo([1, ''])->validate();
        $case->expect($stdout)->contains('3 vulnerabilities detected')->contains('Critical')
            ->contains('fixture-missing-severity')->contains('fixture-new-severity')->validate();
        $case->expect(substr_count($stdout, 'fixture-overlap'))->isEqualTo(1)->validate();
        $case->expect(substr_count($stdout, 'Unknown'))->isEqualTo(2)->validate();
        $case->expect(str_contains($stdout, 'fixture-unaffected'))->isFalse()->validate();
        $case->expect(json_decode(trim(file_get_contents("$directory/requests.log")), true))
            ->isEqualTo(['fixture/library', 'fixture/dev-tool'])->validate();

        if (!function_exists('posix_geteuid')) {
            return;
        }
        file_put_contents("$directory/reply.json", '{"networkError":"Fixture backend is offline"}');
        [$exit, $stdout] = $runAudit($directory, $directory, 'cve');
        $case->expect($exit)->isEqualTo(1)->validate();
        $case->expect($stdout)->contains('3 vulnerabilities detected')->validate();

        file_put_contents("$directory/composer.lock", str_replace('v1.4.0', 'v3.0.0', $lock));
        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect($stdout)->contains('No matching advisories')->validate();
        $case->expect(count(file("$directory/requests.log")))->isEqualTo(1)->validate();

        [$exit, $stdout] = $runAudit($directory, "$directory/other", 'security');
        $case->expect($exit)->isEqualTo(2)->validate();
        $case->expect($stdout)->contains('Fixture backend is offline')->validate();

        $files = glob("$directory/maple-unitary-audit-*/*.cache");
        $case->expect(count($files))->isEqualTo(1)->validate();
        $stored = unserialize(file_get_contents($files[0]), ['allowed_classes' => false]);
        $case->expect($stored['expiresAfter'] > time())->isTrue()->validate();
        $stored['expiresAfter'] = time() - 1;
        file_put_contents($files[0], serialize($stored));

        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(2)->validate();
        $case->expect($stdout)->contains('Fixture backend is offline')->validate();

        $stored['expiresAfter'] = 0;
        $stored['value']['fetchedAt'] = time() - 3601;
        file_put_contents($files[0], serialize($stored));
        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(2)->validate();
        $case->expect($stdout)->contains('Fixture backend is offline')->validate();

        unset($stored['value']['fetchedAt']);
        file_put_contents($files[0], serialize($stored));
        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(2)->validate();
        $case->expect($stdout)->contains('Fixture backend is offline')->validate();

        file_put_contents("$directory/reply.json", '{"body":"{\"advisories\":[]}"}');
        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(0)->validate();
        $case->expect($stdout)->contains('No matching advisories')->validate();
        $case->expect(count(file("$directory/requests.log")))->isEqualTo(6)->validate();

        file_put_contents("$directory/composer.lock", str_replace('fixture/dev-tool', 'fixture/another-tool', $lock));
        file_put_contents("$directory/reply.json", '{"networkError":"Fixture package set changed"}');
        [$exit, $stdout] = $runAudit($directory, $directory, 'security');
        $case->expect($exit)->isEqualTo(2)->validate();
        $case->expect($stdout)->contains('Fixture package set changed')->validate();
    });
});

group('Audit rejects invalid advisory data instead of reporting a clean scan', static function (TestCase $case) use (
    $manifest, $lock, $fakeClient, $runAudit
) {
    CliFixture::withFiles([
        'composer.json' => $manifest,
        'composer.lock' => $lock,
        'client.php' => $fakeClient,
    ], static function (string $directory) use ($case, $runAudit) {
        foreach ([
            ['body' => '', 'status' => 503],
            ['body' => '{'],
            ['body' => '{}'],
            ['body' => '{"advisories":null}'],
            ['body' => '{"advisories":[[]]}'],
            ['body' => '{"advisories":{"fixture/library":{}}}'],
            ['body' => '{"advisories":{"fixture/library":[{"severity":"high"}]}}'],
            ['body' => '{"advisories":{"fixture/library":[{"affectedVersions":">"}]}}'],
        ] as $reply) {
            file_put_contents("$directory/reply.json", json_encode($reply, JSON_THROW_ON_ERROR));
            [$exit, $stdout, $stderr] = $runAudit($directory, $directory, 'security');
            $case->expect([$exit, $stderr])->isEqualTo([2, ''])->validate();
            $case->expect($stdout)->contains('Audit failed:')->validate();
            $case->expect(str_contains($stdout, 'No matching advisories'))->isFalse()->validate();
        }
        file_put_contents("$directory/reply.json", '{"body":"{\"advisories\":{\"fixture/library\":[]}}"}');
        [$exit, $stdout, $stderr] = $runAudit($directory, $directory, 'security');
        $case->expect([$exit, $stderr])->isEqualTo([0, ''])->validate();
        $case->expect($stdout)->contains('No matching advisories')->validate();
        $case->expect(count(file("$directory/requests.log")))->isEqualTo(9)->validate();
    });
});
