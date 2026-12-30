<?php

declare(strict_types=1);

use Qiick\Excubia\Console\CheckCommand;
use Qiick\Excubia\Console\PushCommand;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Laravel\ExcubiaPushCommand;
use Qiick\Excubia\Tests\Support\FakeHttpClient;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\CommandTester;

const PUSH_ENDPOINT = 'https://excubia.example.test/api/v1/reports';
const PUSH_TOKEN = 'project-token-secret';

/**
 * @param  array<string, string>  $environment
 * @param  array<string, mixed>  $app
 * @return array{tester: CommandTester, input: array<string, string>}
 */
function pushTester(FakeHttpClient $client, array $environment, array $app = []): array
{
    $document = ['cache' => ['directory' => 'cache']];

    if ($app !== []) {
        $document['app'] = $app;
    }

    $fixture = dirname(__DIR__).'/Fixtures/Projects/outdated-laravel-10';
    $project = temporaryProject([
        'composer.json' => (string) file_get_contents($fixture.'/composer.json'),
        'composer.lock' => (string) file_get_contents($fixture.'/composer.lock'),
        'excubia.json' => json_encode($document, JSON_THROW_ON_ERROR),
    ]);
    $command = new PushCommand($client, new DateTimeImmutable('2026-11-02 08:00:00', new DateTimeZone('UTC')), $environment);

    return [
        'tester' => new CommandTester($command),
        'input' => ['path' => $project],
    ];
}

function appEnvironment(string $url = 'https://excubia.example.test/'): array
{
    return ['EXCUBIA_APP_URL' => $url, 'EXCUBIA_APP_TOKEN' => PUSH_TOKEN];
}

it('posts the envelope with the bearer token and exits 0', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());

    $exitCode = $tester->execute($input);
    $payload = $client->postedPayloads[0];

    expect($exitCode)->toBe(0)
        ->and($client->lastPostUrl)->toBe(PUSH_ENDPOINT)
        ->and($client->lastHeaders)->toBe(['Authorization' => 'Bearer '.PUSH_TOKEN])
        ->and(array_keys($payload))->toBe(['protocolVersion', 'batchId', 'sentAt', 'report'])
        ->and($payload['protocolVersion'])->toBe(1)
        ->and($payload['batchId'])->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and($payload['sentAt'])->toBe('2026-11-02T08:00:00Z')
        ->and(array_keys($payload['report']))->toBe(['schemaVersion', 'generatedAt', 'excubiaVersion', 'project', 'checks', 'upgradePlan', 'licenses'])
        ->and($payload['report']['schemaVersion'])->toBe(1)
        ->and($payload['report']['generatedAt'])->toBe('2026-11-02T08:00:00Z')
        ->and($payload['report']['project'])->toBe(['php' => ['version' => '8.1.0', 'cycle' => null, 'securitySupportEndsOn' => null, 'activeSupportEndsOn' => null], 'laravel' => ['version' => 'v10.48.22', 'cycle' => null, 'securitySupportEndsOn' => null, 'activeSupportEndsOn' => null], 'node' => null])
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain(PUSH_TOKEN)
        ->and($tester->getDisplay())->toBe('Report sent to excubia-app (batch '.$payload['batchId'].').'.PHP_EOL)
        ->and($tester->getDisplay())->not->toContain(PUSH_TOKEN);
});

it('uses a new batch id on every run', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());

    $tester->execute($input);
    $tester->execute($input);

    expect($client->postedPayloads)->toHaveCount(2)
        ->and($client->postedPayloads[0]['batchId'])->not->toBe($client->postedPayloads[1]['batchId']);
});

it('reads the app keys from excubia.json and lets the environment win', function () {
    $fromFile = new FakeHttpClient(['https://file.example.test/api/v1/reports' => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($fromFile, [], ['url' => 'https://file.example.test', 'token' => 'file-token']);

    expect($tester->execute($input))->toBe(0)
        ->and($fromFile->lastHeaders)->toBe(['Authorization' => 'Bearer file-token']);

    $fromEnvironment = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($fromEnvironment, appEnvironment(), ['url' => 'https://file.example.test', 'token' => 'file-token']);

    expect($tester->execute($input))->toBe(0)
        ->and($fromEnvironment->lastPostUrl)->toBe(PUSH_ENDPOINT)
        ->and($fromEnvironment->lastHeaders)->toBe(['Authorization' => 'Bearer '.PUSH_TOKEN]);
});

it('warns on stderr when app.token is set in excubia.json, and still sends', function () {
    $client = new FakeHttpClient(['https://file.example.test/api/v1/reports' => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, [], ['url' => 'https://file.example.test', 'token' => 'file-token']);

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(0)
        ->and($tester->getErrorOutput())->toContain(CheckCommand::APP_TOKEN_IN_FILE_WARNING)
        ->and($tester->getErrorOutput())->not->toContain('file-token')
        ->and($tester->getDisplay())->not->toContain(CheckCommand::APP_TOKEN_IN_FILE_WARNING);
});

it('prints no token warning when the token comes from the environment only', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment(), ['url' => 'https://file.example.test']);

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(0)
        ->and($tester->getErrorOutput())->not->toContain(CheckCommand::APP_TOKEN_IN_FILE_WARNING);
});

it('requires an environment destination when the token comes from the environment', function (array $environment) {
    $client = new FakeHttpClient([]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, [...$environment, 'EXCUBIA_APP_TOKEN' => PUSH_TOKEN], ['url' => 'https://file.example.test']);

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(2)
        ->and($tester->getErrorOutput())->toContain('Set EXCUBIA_APP_URL when using EXCUBIA_APP_TOKEN')
        ->and($tester->getErrorOutput())->not->toContain(PUSH_TOKEN)
        ->and($client->postedPayloads)->toBe([]);
})->with([
    'missing URL' => [[]],
    'empty URL' => [['EXCUBIA_APP_URL' => '']],
    'blank URL' => [['EXCUBIA_APP_URL' => '  ']],
]);

it('warns about app.token in excubia.json on check too, keeping the JSON report clean', function () {
    $fixture = dirname(__DIR__).'/Fixtures/Projects/outdated-laravel-10';
    $project = temporaryProject([
        'composer.json' => (string) file_get_contents($fixture.'/composer.json'),
        'composer.lock' => (string) file_get_contents($fixture.'/composer.lock'),
        'excubia.json' => json_encode([
            'cache' => ['directory' => 'cache'],
            'app' => ['token' => 'file-token'],
        ], JSON_THROW_ON_ERROR),
    ]);
    $tester = new CommandTester(new CheckCommand(new FakeHttpClient([])));

    $tester->execute([
        'path' => $project,
        '--offline' => true,
        '--only' => 'php-eol',
        '--format' => 'json',
        '--no-banner' => true,
        '--fail-on' => 'none',
    ], ['capture_stderr_separately' => true]);

    expect($tester->getErrorOutput())->toContain(CheckCommand::APP_TOKEN_IN_FILE_WARNING)
        ->and(json_decode($tester->getDisplay(), true))->toBeArray();
});

it('exits 2 without sending when the url or token is missing', function (array $environment, string $message) {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, $environment);

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(2)
        ->and($tester->getErrorOutput())->toContain($message)
        ->and($client->postedPayloads)->toBe([]);
})->with([
    'no url' => [['EXCUBIA_APP_TOKEN' => PUSH_TOKEN], 'EXCUBIA_APP_URL'],
    'no token' => [['EXCUBIA_APP_URL' => 'https://excubia.example.test'], 'EXCUBIA_APP_TOKEN'],
    'empty values' => [['EXCUBIA_APP_URL' => '', 'EXCUBIA_APP_TOKEN' => ''], 'EXCUBIA_APP_URL'],
]);

it('refuses plain http unless the host is localhost', function () {
    $client = new FakeHttpClient(['http://localhost:8000/api/v1/reports' => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment('http://excubia.example.test'));

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(2)
        ->and($tester->getErrorOutput())->toContain('HTTPS')
        ->and($client->postedPayloads)->toBe([]);

    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment('http://localhost:8000'));

    expect($tester->execute($input))->toBe(0)
        ->and($client->lastPostUrl)->toBe('http://localhost:8000/api/v1/reports');
});

it('exits 3 with a clear message when the app rejects the token or is unreachable', function () {
    $rejecting = new FakeHttpClient([], [
        PUSH_ENDPOINT => new DataSourceUnavailableException('http', 'The data source returned HTTP 401.', httpStatus: 401),
    ]);
    ['tester' => $tester, 'input' => $input] = pushTester($rejecting, appEnvironment());

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(3)
        ->and($tester->getErrorOutput())->toContain('rejected the project token (HTTP 401)')
        ->and($tester->getErrorOutput())->not->toContain(PUSH_TOKEN);

    ['tester' => $tester, 'input' => $input] = pushTester(new FakeHttpClient([]), appEnvironment());

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(3)
        ->and($tester->getErrorOutput())->toContain('could not be reached at '.PUSH_ENDPOINT);
});

it('does not print URL credentials when the app is unreachable or requests are listed', function () {
    $unreachable = new FakeHttpClient([], [
        'https://push-user:url-password@excubia.example.test/api/v1/reports' => new DataSourceUnavailableException('http', 'The data source did not respond.'),
    ]);
    ['tester' => $tester, 'input' => $input] = pushTester($unreachable, appEnvironment('https://push-user:url-password@excubia.example.test/'));

    expect($tester->execute($input, ['capture_stderr_separately' => true, 'verbosity' => OutputInterface::VERBOSITY_VERBOSE]))->toBe(3)
        ->and($tester->getErrorOutput())->toContain('could not be reached at '.PUSH_ENDPOINT)
        ->and($tester->getErrorOutput())->toContain('POST '.PUSH_ENDPOINT)
        ->and($tester->getErrorOutput().$tester->getDisplay())->not->toContain('url-password')
        ->and($tester->getErrorOutput().$tester->getDisplay())->not->toContain('push-user');
});

it('does not print the token when requests are listed', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());

    $tester->execute($input, ['verbosity' => OutputInterface::VERBOSITY_VERBOSE]);

    expect($tester->getDisplay())->toContain('POST '.PUSH_ENDPOINT)
        ->and($tester->getDisplay())->not->toContain(PUSH_TOKEN);
});

it('exits 2 when composer.lock is missing', function () {
    ['tester' => $tester, 'input' => $input] = pushTester(new FakeHttpClient([]), appEnvironment());
    $input['path'] = temporaryProject([]);

    expect($tester->execute($input, ['capture_stderr_separately' => true]))->toBe(2)
        ->and($tester->getErrorOutput())->toContain('composer.lock');
});

it('names the artisan alias', function () {
    expect((new ExcubiaPushCommand)->getName())->toBe('excubia:push');
});

it('does not send and exits 3 with --strict when a data source failure skipped a check', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());

    expect($tester->execute($input + ['--strict' => true], ['capture_stderr_separately' => true]))->toBe(3)
        ->and($client->postedPayloads)->toBe([])
        ->and($tester->getErrorOutput())->toContain('endoflife.date did not respond.')
        ->and($tester->getErrorOutput())->toContain('The report was not sent.');

    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());

    expect($tester->execute($input))->toBe(0)
        ->and($client->postedPayloads)->toHaveCount(1)
        ->and(json_encode($client->postedPayloads[0]['report'], JSON_THROW_ON_ERROR))->toContain('"skipReason":"data-source-failure"');
});

it('uses the selected config file instead of the default when pushing', function () {
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, appEnvironment());
    $config = $input['path'].'/strict.json';
    file_put_contents($config, '{"strict":true,"cache":{"directory":"cache"}}');

    expect($tester->execute($input + ['--config' => $config], ['capture_stderr_separately' => true]))->toBe(3)
        ->and($tester->getErrorOutput())->toContain('The report was not sent.')
        ->and($client->postedPayloads)->toBe([]);
});

it('pushes a deploy using an alternate config when the environment values are blank', function () {
    $endpoint = 'https://file.example.test/api/v1/reports';
    $client = new FakeHttpClient([$endpoint => ['stored' => true]]);
    ['tester' => $tester, 'input' => $input] = pushTester($client, ['EXCUBIA_APP_URL' => '', 'EXCUBIA_APP_TOKEN' => '']);
    $config = $input['path'].'/alternate.json';
    file_put_contents($config, '{"app":{"url":"https://file.example.test","token":"example-token"},"cache":{"directory":"cache"},"release":"test-deploy"}');

    $exitCode = $tester->execute($input + ['--config' => $config, '--deploy' => true], ['capture_stderr_separately' => true]);

    expect($exitCode)->toBe(0)
        ->and($client->lastPostUrl)->toBe($endpoint)
        ->and($client->postedPayloads[0]['report']['release'])->toBe('test-deploy')
        ->and($client->postedPayloads[0]['report']['deployedAt'])->toBe('2026-11-02T08:00:00Z')
        ->and($tester->getDisplay())->toBe('Deploy marker and report sent to excubia-app (batch '.$client->postedPayloads[0]['batchId'].").\n");
});

it('uses ordinary non-strict pushes when the shared command receives no options', function () {
    $project = temporaryProject([
        'composer.json' => '{"require":{"php":"^8.1"}}',
        'composer.lock' => '{"packages":[]}',
        'excubia.json' => '{"cache":{"directory":"cache"},"release":"test-release"}',
    ]);
    $client = new FakeHttpClient([PUSH_ENDPOINT => ['stored' => true]]);
    $command = new PushCommand($client, new DateTimeImmutable('2026-11-02T08:00:00Z'), appEnvironment());
    $output = new BufferedOutput;

    expect($command->runWithOptions($project, [], $output))->toBe(0)
        ->and($client->postedPayloads[0]['report'])->not->toHaveKey('deployedAt')
        ->and(array_column($client->postedPayloads[0]['report']['checks'], 'status', 'checkId')['php-eol'])->toBe('skipped')
        ->and($output->fetch())->toBe('Report sent to excubia-app (batch '.$client->postedPayloads[0]['batchId'].").\n");
});
