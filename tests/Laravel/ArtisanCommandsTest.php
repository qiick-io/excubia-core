<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Qiick\Excubia\Console\CheckCommand;
use Qiick\Excubia\Enums\ReportFormatEnum;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Services\ReleaseService;
use Qiick\Excubia\Services\ResponseCacheService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Copy of the outdated Laravel 10 fixture whose cache already holds the
 * PHP end-of-life response, so `excubia:check --offline` needs no network.
 */
function cachedOutdatedProject(): string
{
    $fixture = dirname(__DIR__).'/Fixtures/Projects/outdated-laravel-10';
    $project = temporaryProject([
        'composer.json' => (string) file_get_contents($fixture.'/composer.json'),
        'composer.lock' => (string) file_get_contents($fixture.'/composer.lock'),
        'excubia.json' => json_encode(['cache' => ['directory' => 'cache']], JSON_THROW_ON_ERROR),
    ]);
    $seed = new CommandTester(new CheckCommand(new FakeHttpClient([
        'https://endoflife.date/api/php.json' => phpCyclesWithRunningPhpEnded(),
    ])));
    $seed->execute(['path' => $project, '--only' => 'php-eol', '--fail-on' => 'none', '--no-banner' => true]);

    return $project;
}

/**
 * Artisan reports the running PHP version even with an empty manifest.
 * Seed its data source locally so push can scan without an HTTP request.
 *
 * @param  list<array{name: string, version: string, 'notification-url': string}>  $packages
 */
function cachedArtisanPushProject(array $packages = []): string
{
    $project = temporaryProject([
        'composer.json' => '{}',
        'composer.lock' => json_encode(['packages' => $packages, 'packages-dev' => []], JSON_THROW_ON_ERROR),
        'excubia.json' => '{"cache":{"directory":"cache"}}',
    ]);
    $cache = new ResponseCacheService($project.'/cache', 24, false, false);
    $cache->remember('https://endoflife.date/api/php.json', static fn (): array => []);

    return $project;
}

it('registers excubia:check and excubia:push', function () {
    expect(array_keys(Artisan::all()))->toContain('excubia:check', 'excubia:push');
});

it('checks the application base path and exits by --fail-on', function (string $failOn, int $exitCode) {
    $this->app->setBasePath(cachedOutdatedProject());

    $this->artisan('excubia:check', [
        '--only' => 'php-eol',
        '--offline' => true,
        '--fail-on' => $failOn,
        '--no-banner' => true,
    ])
        ->expectsOutputToContain('Security support ended')
        ->assertExitCode($exitCode);
})->with([
    'critical fails' => ['critical', 1],
    'none passes' => ['none', 0],
]);

it('runs dependency-licenses from the lockfiles in Artisan', function () {
    $this->app->setBasePath(dirname(__DIR__).'/Fixtures/Projects/licenses');

    $this->artisan('excubia:check', [
        '--only' => 'dependency-licenses',
        '--offline' => true,
        '--fail-on' => 'high',
        '--no-banner' => true,
    ])
        ->expectsOutputToContain('License denied by checks.dependency-licenses.denied: SSPL-1.0.')
        ->assertExitCode(1);
});

it('runs env-example-sync on the application base path in Artisan, without reading .env', function () {
    $this->app->setBasePath(temporaryProject([
        'composer.lock' => '{"packages": [], "packages-dev": []}',
        'config/services.php' => "<?php\nreturn ['stripe' => env('STRIPE_SECRET')];\n",
        '.env.example' => "APP_NAME=Laravel\n",
        '.env' => "STRIPE_SECRET=artisan-sentinel-value\n",
    ]));

    $this->artisan('excubia:check', [
        '--only' => 'env-example-sync',
        '--offline' => true,
        '--fail-on' => 'low',
        '--no-banner' => true,
    ])
        ->expectsOutputToContain('STRIPE_SECRET is read by config/services.php but missing from .env.example.')
        ->doesntExpectOutputToContain('artisan-sentinel-value')
        ->assertExitCode(1);
});

it('prints only the report on stdout of excubia:check for every machine-readable format', function (ReportFormatEnum $format) {
    $this->app->setBasePath(cachedOutdatedProject());

    Artisan::call('excubia:check', ['--only' => 'php-eol', '--offline' => true, '--fail-on' => 'none', '--format' => $format->value]);
    $stdout = Artisan::output();

    expect($stdout)->not->toContain('Health checks for Laravel apps.')
        ->and(json_decode($stdout, true, 512, JSON_THROW_ON_ERROR))->toBeArray();
})->with(fn (): array => array_values(array_filter(ReportFormatEnum::cases(), static fn (ReportFormatEnum $format): bool => $format->isMachineReadable())));

it('still prints the banner before the excubia:check table', function () {
    $this->app->setBasePath(cachedOutdatedProject());

    Artisan::call('excubia:check', ['--only' => 'php-eol', '--offline' => true, '--fail-on' => 'none']);

    expect(Artisan::output())->toContain('Health checks for Laravel apps.');
});

it('exits 2 when the application has no composer.lock', function () {
    $this->app->setBasePath(temporaryProject([]));

    $this->artisan('excubia:check', ['--offline' => true, '--no-banner' => true])
        ->expectsOutputToContain('composer.lock')
        ->assertExitCode(2);
});

it('uses the explicit push configuration and treats an empty config option as omitted', function () {
    $project = temporaryProject([
        'composer.json' => '{}',
        'composer.lock' => '{"packages": [], "packages-dev": []}',
        'excubia.json' => '{',
        'custom.json' => '{',
    ]);
    $this->app->setBasePath($project);

    $this->artisan('excubia:push', ['--config' => $project.'/custom.json'])
        ->expectsOutputToContain('custom.json] is not valid JSON.')
        ->assertExitCode(2);

    $this->artisan('excubia:push', ['--config' => ''])
        ->expectsOutputToContain('excubia.json] is not valid JSON.')
        ->assertExitCode(2);
});

it('rejects a non-string config option when push is called from PHP', function () {
    expect(fn () => Artisan::call('excubia:push', ['--config' => 42]))
        ->toThrow(InvalidConfigurationException::class, '--config must be a string.');
});

it('exits 2 without a push destination and reports a missing release only for a deploy', function () {
    $this->app->setBasePath(cachedArtisanPushProject());
    $variables = ['EXCUBIA_APP_URL', 'EXCUBIA_APP_TOKEN', 'EXCUBIA_RELEASE', ...ReleaseService::PLATFORM_VARIABLES];
    $originalValues = [];

    foreach ($variables as $variable) {
        $originalValues[$variable] = getenv($variable);
        putenv($variable);
    }

    try {
        $this->artisan('excubia:push')
            ->expectsOutputToContain('No excubia-app URL')
            ->doesntExpectOutputToContain('No release identifier was found')
            ->assertExitCode(2);
        $this->artisan('excubia:push', ['--deploy' => true])
            ->expectsOutputToContain('No release identifier was found')
            ->expectsOutputToContain('No excubia-app URL')
            ->assertExitCode(2);
    } finally {
        foreach ($originalValues as $variable => $value) {
            putenv($value === false ? $variable : $variable.'='.$value);
        }
    }
});

it('stops a strict Artisan push when a data source is unavailable', function (bool|int $strictOption) {
    // Packagist rejects a package name without a vendor before making any request.
    $this->app->setBasePath(cachedArtisanPushProject([
        ['name' => 'missing-vendor', 'version' => '1.0.0', 'notification-url' => 'https://packagist.org/downloads/'],
    ]));

    $this->artisan('excubia:push', ['--strict' => $strictOption])
        ->expectsOutputToContain('--strict: checks were skipped because a data source failed:')
        ->expectsOutputToContain('The report was not sent.')
        ->assertExitCode(3);
})->with([
    'console flag' => [true],
    'truthy option passed from PHP' => [1],
]);

it('puts the Laravel environment in the excubia:check report and omits one that is not a short name', function () {
    $this->app->setBasePath(cachedOutdatedProject());
    $report = static function (): array {
        Artisan::call('excubia:check', ['--only' => 'php-eol', '--offline' => true, '--fail-on' => 'none', '--no-banner' => true, '--format' => 'json']);

        return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    };

    expect($report()['environment'])->toBe('testing');

    $this->app['env'] = 'staging';

    expect($report()['environment'])->toBe('staging');

    $this->app['env'] = 'staging.example.com';

    expect($report())->not->toHaveKey('environment');
});

it('puts the release from the environment in the excubia:check report, without the git fallback', function () {
    $project = cachedOutdatedProject();
    file_put_contents($project.'/.git', 'gitdir: '.temporaryProject(['HEAD' => "0123456789abcdef0123456789abcdef01234567\n"])."\n");
    $this->app->setBasePath($project);
    $report = static function (): array {
        Artisan::call('excubia:check', ['--only' => 'php-eol', '--offline' => true, '--fail-on' => 'none', '--no-banner' => true, '--format' => 'json']);

        return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    };

    expect($report())->not->toHaveKey('release');

    putenv('EXCUBIA_RELEASE=v5.1.0');

    try {
        expect($report()['release'])->toBe('v5.1.0');
    } finally {
        putenv('EXCUBIA_RELEASE');
    }
});
