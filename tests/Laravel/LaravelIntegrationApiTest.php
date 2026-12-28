<?php

declare(strict_types=1);

use Illuminate\Cache\Events\CacheHit;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Events\RequestHandled;
use JsonSchema\Validator;
use Qiick\Excubia\Contracts\RuntimeSamplerContract;
use Qiick\Excubia\Data\LaravelReportData;
use Qiick\Excubia\Data\LocalTelemetryDrainData;
use Qiick\Excubia\Data\LocalTelemetryOptionsData;
use Qiick\Excubia\Data\RuntimeTypeData;
use Qiick\Excubia\Enums\RuntimeTypeEnum;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Exceptions\LockfileNotFoundException;
use Qiick\Excubia\Laravel\LaravelReportService;
use Qiick\Excubia\Laravel\LocalTelemetryService;
use Qiick\Excubia\Services\RuntimeBufferService;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/** Reflect the types and named arguments PHP consumers can call or read. */
it('matches the published PHP API snapshot', function () {
    $snapshot = [];
    $documentation = (string) file_get_contents(dirname(__DIR__, 2).'/docs/public-api.md');

    foreach (glob(dirname(__DIR__, 2).'/src/*/*.php') as $file) {
        if (! str_contains((string) file_get_contents($file), '* @api')) {
            continue;
        }

        $type = new ReflectionClass('Qiick\\Excubia\\'.basename(dirname($file)).'\\'.basename($file, '.php'));
        expect($documentation)->toContain($type->getName());

        if (str_contains((string) $type->getDocComment(), '@api catch-only')) {
            expect($type->implementsInterface(Throwable::class))->toBeTrue();
            $snapshot[$type->getName()] = 'catch-only';

            continue;
        }

        $members = [];

        foreach ($type->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->getDeclaringClass()->getName() === $type->getName()) {
                $members[] = '$'.$property->getName().': '.$property->getType();
            }
        }

        foreach ($type->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->getDeclaringClass()->getName() !== $type->getName()) {
                continue;
            }

            $parameters = [];

            foreach ($method->getParameters() as $parameter) {
                $parameters[] = $parameter->getType().' $'.$parameter->getName().($parameter->isDefaultValueAvailable() ? ' = '.json_encode($parameter->getDefaultValue(), JSON_THROW_ON_ERROR) : '');
            }

            $members[] = ($method->isStatic() ? 'static ' : '').$method->getName().'('.implode(', ', $parameters).')'.($method->hasReturnType() ? ': '.$method->getReturnType() : '');
        }

        sort($members);
        $snapshot[$type->getName()] = ['isReadonly' => $type->isReadOnly(), 'members' => $members];
    }

    ksort($snapshot);
    expect($snapshot)->toBe(contractSnapshot('phpApi'));
});

it('runs an in-process report with live posture, the selected config, and a fake HTTP transport', function () {
    $project = temporaryProject([
        'composer.json' => '{}',
        'composer.lock' => '{"packages":[],"packages-dev":[]}',
        'excubia.json' => 'invalid',
        'report-config.json' => json_encode([
            'cache' => ['directory' => temporaryProject([])],
            'checks' => ['laravel-database' => ['connections' => ['report-fixture-replica']]],
        ], JSON_THROW_ON_ERROR),
    ]);
    $this->app->setBasePath($project);
    config([
        'app.debug' => true,
        'database.connections.report-fixture-replica' => ['driver' => 'sqlite', 'database' => $project.'/missing/replica.sqlite', 'prefix' => ''],
    ]);
    $this->app->instance('env', 'production');
    $transport = new MockHttpClient(static fn (): MockResponse => new MockResponse('Unavailable', ['http_code' => 503]));

    $report = (new LaravelReportService($transport))->report($this->app, $project.'/report-config.json', new DateTimeImmutable('2026-12-28T12:34:56Z'));
    $checks = array_column($report->payload['checks'], null, 'checkId');
    $document = json_decode(json_encode($report->payload, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
    $validator = new Validator;
    $validator->validate($document, (object) ['$ref' => 'file://'.dirname(__DIR__, 2).'/docs/report-schema.json']);

    expect($report)->toBeInstanceOf(LaravelReportData::class)
        ->and($report->payload['generatedAt'])->toBe('2026-12-28T12:34:56Z')
        ->and($checks['laravel-debug-mode']['status'])->toBe('fail')
        ->and(array_column($checks['laravel-database']['findings'], 'subject'))->toContain('report-fixture-replica')
        ->and($checks['php-eol']['findings'][0]['skipReason'])->toBe('data-source-failure')
        ->and($transport->getRequestsCount())->toBeGreaterThan(0)
        ->and($validator->getErrors())->toBe([]);
});

it('reports invalid configuration and missing lockfiles through the public exceptions', function () {
    $project = temporaryProject(['composer.json' => '{}', 'invalid.json' => 'invalid']);
    $this->app->setBasePath($project);
    $report = new LaravelReportService;

    expect(fn () => $report->report($this->app, $project.'/invalid.json'))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $report->report($this->app))->toThrow(LockfileNotFoundException::class);
});

/** @param  array<string, mixed>  $document */
function localTelemetryConfig(Application $application, array $document): string
{
    $application->useStoragePath(temporaryProject([]));

    return temporaryProject(['monitoring.json' => json_encode((object) $document, JSON_THROW_ON_ERROR)]).'/monitoring.json';
}

it('lists wire values and their distinct configuration keys', function () {
    $types = (new LocalTelemetryService)->runtimeTypes();

    expect($types[0])->toBeInstanceOf(RuntimeTypeData::class)
        ->and($types[0]->value)->toBe('request')
        ->and(array_column($types, 'configurationKey', 'value'))->toMatchArray([
            'request' => 'requests',
            'notification' => 'notifications',
            'health' => 'health',
        ])
        ->and(array_column($types, 'value'))->toBe(array_column(RuntimeTypeEnum::cases(), 'value'));
});

it('registers only selected listeners and captures each event and exception once across repeated calls', function () {
    $path = localTelemetryConfig($this->app, [
        'runtime' => ['enabled' => true, 'cache' => ['sampleRate' => 1]],
        'exceptions' => ['enabled' => true],
    ]);
    $telemetry = new LocalTelemetryService;
    $events = $this->app->make('events');
    $requestListeners = count($events->getListeners(RequestHandled::class));
    $options = new LocalTelemetryOptionsData($path, ['cache'], ['cache' => 0.0]);
    $telemetry->register($this->app, $options);
    $telemetry->register($this->app, $options);

    $events->dispatch(new CacheHit('array', 'integration-fixture', 'value'));
    $this->app->make(ExceptionHandler::class)->report(new RuntimeException('example exception'));
    $this->app->terminate();

    $runtime = [];
    $exceptions = [];
    $result = $telemetry->drain($this->app, $options, function (string $batchId, array $entries) use (&$runtime): bool {
        $runtime = $entries;

        return true;
    }, function (string $batchId, array $entries) use (&$exceptions): bool {
        $exceptions = $entries;

        return true;
    });

    expect(array_column($runtime, 'type'))->toBe(['cache'])
        ->and($runtime[0]['sampleRate'])->toEqual(1)
        ->and($runtime[0]['hits'])->toBe(1)
        ->and(array_column($exceptions, 'class'))->toBe([RuntimeException::class])
        ->and($exceptions[0]['count'])->toBe(1)
        ->and($result->runtime)->toBe(1)
        ->and($result->exceptions)->toBe(1)
        ->and($events->getListeners(RequestHandled::class))->toHaveCount($requestListeners);
});

it('honours disabled collection and rejects invalid type or sample-rate overrides', function () {
    $path = localTelemetryConfig($this->app, []);
    $this->app->bind(RuntimeSamplerContract::class, static fn () => throw new LogicException('Disabled runtime must not resolve the sampler'));
    $telemetry = new LocalTelemetryService;
    $events = $this->app->make('events');
    $listeners = $events->getListeners(CacheHit::class);
    $telemetry->register($this->app, new LocalTelemetryOptionsData($path, ['cache']));

    expect($events->getListeners(CacheHit::class))->toBe($listeners)
        ->and(fn () => $telemetry->register($this->app, new LocalTelemetryOptionsData($path, ['requests'])))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $telemetry->register($this->app, new LocalTelemetryOptionsData($path, [], ['missing' => 0.5])))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $telemetry->register($this->app, new LocalTelemetryOptionsData($path, [], ['cache' => NAN])))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $telemetry->register($this->app, new LocalTelemetryOptionsData($path, [], ['cache' => -0.1])))->toThrow(InvalidConfigurationException::class)
        ->and(fn () => $telemetry->register($this->app, new LocalTelemetryOptionsData($path, [], ['cache' => 1.1])))->toThrow(InvalidConfigurationException::class);
});

it('keeps a failed batch with its ID, then acknowledges it and the subsequent batch in order', function () {
    $options = new LocalTelemetryOptionsData(localTelemetryConfig($this->app, []), []);
    $telemetry = new LocalTelemetryService;
    $older = ['type' => 'request', 'bucket' => '2026-12-28T11:00:00Z', 'route' => 'dashboard', 'method' => 'GET', 'statusClass' => '2xx', 'sampleRate' => 1, 'count' => 1, 'errorCount' => 0, 'totalMs' => 20, 'maxMs' => 20];
    $newer = [...$older, 'bucket' => '2026-12-28T11:01:00Z'];
    $buffer = new RuntimeBufferService($this->app->storagePath('excubia/runtime'), 1_048_576);
    $buffer->append([$older]);
    $failedId = null;
    $shouldNotStore = static fn () => throw new LogicException('No batch should be delivered');
    $failure = function (string $batchId, array $entries) use (&$failedId, $older): never {
        expect($entries)->toBe([$older]);
        $failedId = $batchId;

        throw new RuntimeException('database unavailable');
    };

    expect(fn () => $telemetry->drain($this->app, $options, $failure, $shouldNotStore))->toThrow(RuntimeException::class, 'database unavailable');
    $buffer->append([$newer]);
    $seen = [];
    $store = function (string $batchId, array $entries) use (&$seen, $failedId): bool {
        $seen[$batchId] = $entries;

        return $batchId !== $failedId;
    };
    $stored = $telemetry->drain($this->app, $options, $store, $shouldNotStore);

    expect(array_key_first($seen))->toBe($failedId)
        ->and(array_values($seen))->toBe([[$older], [$newer]])
        ->and($stored)->toEqual(new LocalTelemetryDrainData(1, 0))
        ->and($telemetry->drain($this->app, $options, $shouldNotStore, $shouldNotStore))->toEqual(new LocalTelemetryDrainData(0, 0));
});

it('samples enabled server and health types before delivery and samples health once per UTC minute', function () {
    $path = localTelemetryConfig($this->app, [
        'runtime' => ['enabled' => true, 'server' => ['name' => 'fixture'], 'health' => ['checks' => ['laravel-maintenance-mode']]],
    ]);
    $options = new LocalTelemetryOptionsData($path, ['server', 'health']);
    $telemetry = new LocalTelemetryService;
    $aggregates = [];
    $store = function (string $batchId, array $entries) use (&$aggregates): bool {
        $aggregates = $entries;

        return true;
    };
    $shouldNotStore = static fn () => throw new LogicException('No batch should be delivered');
    $at = new DateTimeImmutable('2026-12-28T12:34:56Z');

    expect($telemetry->drain($this->app, $options, $shouldNotStore, $shouldNotStore, false, $at)->runtime)->toBe(0);
    $telemetry->drain($this->app, $options, $store, $shouldNotStore, true, $at);
    $byType = array_column($aggregates, null, 'type');
    expect(array_keys($byType))->toBe(['server', 'health'])
        ->and($byType['server']['server'])->toBe('fixture')
        ->and($byType['server']['bucket'])->toBe('2026-12-28T12:34:00Z')
        ->and($byType['health']['checkId'])->toBe('laravel-maintenance-mode');

    $telemetry->drain($this->app, $options, $store, $shouldNotStore, true, $at);
    expect(array_column($aggregates, 'type'))->toBe(['server']);
});
