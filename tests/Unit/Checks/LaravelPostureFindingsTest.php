<?php

declare(strict_types=1);

use Qiick\Excubia\Checks\LaravelApiTokensCheck;
use Qiick\Excubia\Checks\LaravelBackupsCheck;
use Qiick\Excubia\Checks\LaravelCashierCheck;
use Qiick\Excubia\Checks\LaravelDatabaseCheck;
use Qiick\Excubia\Checks\LaravelDebugModeCheck;
use Qiick\Excubia\Checks\LaravelDevPackagesCheck;
use Qiick\Excubia\Checks\LaravelFailedJobsCheck;
use Qiick\Excubia\Checks\LaravelOctaneConfigCheck;
use Qiick\Excubia\Checks\LaravelPendingMigrationsCheck;
use Qiick\Excubia\Checks\LaravelProductionCachesCheck;
use Qiick\Excubia\Checks\LaravelProductionDriversCheck;
use Qiick\Excubia\Checks\LaravelQueueBacklogCheck;
use Qiick\Excubia\Checks\LaravelQueueWorkersCheck;
use Qiick\Excubia\Checks\LaravelRedisMemoryCheck;
use Qiick\Excubia\Checks\LaravelReverbCheck;
use Qiick\Excubia\Checks\LaravelSchedulerHeartbeatCheck;
use Qiick\Excubia\Checks\LaravelSessionSecurityCheck;
use Qiick\Excubia\Checks\LaravelStorageCheck;
use Qiick\Excubia\Checks\PhpOpcacheCheck;
use Qiick\Excubia\Checks\PhpProductionIniCheck;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\LaravelPostureData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;

/**
 * Exact findings of the posture checks for hand-built postures: the boundary
 * values and full messages the Laravel integration tests cannot pin down.
 */
const POSTURE_FINDINGS_COLLECTED_AT = '2026-11-03 12:00:00';

/**
 * A healthy production posture with the given constructor arguments replaced.
 *
 * @param  array<string, mixed>  $overrides  named LaravelPostureData arguments
 * @param  list<string>  $requiredPackageNames
 */
function postureFindingsSnapshot(array $overrides = [], array $requiredPackageNames = []): ProjectSnapshotData
{
    return new ProjectSnapshotData(null, null, [], [], null, laravelPosture: new LaravelPostureData(...[
        'environment' => 'production',
        'isDebugModeEnabled' => false,
        'isConfigurationCached' => true,
        'areRoutesCached' => true,
        'areEventsCached' => true,
        'isMaintenanceModeActive' => false,
        'pendingMigrations' => [],
        'failedJobCount' => 0,
        'oldestFailedJobAt' => null,
        'isSchedulerHeartbeatReadable' => true,
        'schedulerHeartbeatAt' => null,
        'collectedAt' => postureFindingsCollectedAt(),
        ...$overrides,
    ]), requiredPackageNames: $requiredPackageNames);
}

function postureFindingsCollectedAt(): DateTimeImmutable
{
    return new DateTimeImmutable(POSTURE_FINDINGS_COLLECTED_AT, new DateTimeZone('UTC'));
}

it('reports an unreachable connection with a numeric name as text', function () {
    $result = (new LaravelDatabaseCheck)->run(
        postureFindingsSnapshot(['databaseConnectionReachability' => ['mysql' => true, '1' => false]]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings)->toHaveCount(1)
        ->and($result->findings[0]->subject)->toBe('1')
        ->and($result->findings[0]->message)->toBe('The database connection 1 did not answer a trivial query (unreachable, refused or not configured).')
        ->and($result->findings[0]->details)->toBe(['connection' => '1']);
});

it('allows debug mode in the local and testing environments only', function (string $environment, int $expectedFindings) {
    $result = (new LaravelDebugModeCheck)->run(
        postureFindingsSnapshot(['environment' => $environment, 'isDebugModeEnabled' => true]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings)->toHaveCount($expectedFindings);
})->with([
    'local' => ['local', 0],
    'testing' => ['testing', 0],
    'staging' => ['staging', 1],
]);

it('reports every enabled development package that production requires', function () {
    $result = (new LaravelDevPackagesCheck)->run(
        postureFindingsSnapshot(['enabledDevelopmentPackageNames' => ['laravel/pail', 'laravel/telescope', 'barryvdh/laravel-debugbar']], ['laravel/telescope', 'barryvdh/laravel-debugbar']),
        ExcubiaConfigurationData::defaults(),
    );

    expect(array_map(static fn (FindingData $finding): string => $finding->subject, $result->findings))->toBe(['laravel/telescope', 'barryvdh/laravel-debugbar']);
});

it('rounds the failed job age down to whole hours and turns high at the threshold', function () {
    $configuration = ExcubiaConfigurationData::defaults();
    $threshold = $configuration->failedJobHighSeverityAfterHours;
    $justUnderAnHour = (new LaravelFailedJobsCheck)->run(postureFindingsSnapshot([
        'failedJobCount' => 1,
        'oldestFailedJobAt' => postureFindingsCollectedAt()->modify('-3599 seconds'),
    ]), $configuration)->findings[0];
    $oneHour = (new LaravelFailedJobsCheck)->run(postureFindingsSnapshot([
        'failedJobCount' => 2,
        'oldestFailedJobAt' => postureFindingsCollectedAt()->modify('-3600 seconds'),
    ]), $configuration)->findings[0];
    $atThreshold = (new LaravelFailedJobsCheck)->run(postureFindingsSnapshot([
        'failedJobCount' => 2,
        'oldestFailedJobAt' => postureFindingsCollectedAt()->modify('-'.$threshold.' hours'),
    ]), $configuration)->findings[0];

    expect($justUnderAnHour->message)->toBe('1 failed job. The oldest failed 0 hours ago.')
        ->and($justUnderAnHour->severity)->toBe(SeverityEnum::Medium)
        ->and($oneHour->message)->toBe('2 failed jobs. The oldest failed 1 hour ago.')
        ->and($atThreshold->message)->toBe('2 failed jobs. The oldest failed '.$threshold.' hours ago.')
        ->and($atThreshold->severity)->toBe(SeverityEnum::High);
});

it('names up to three pending migrations', function (array $migrations, string $message) {
    $result = (new LaravelPendingMigrationsCheck)->run(
        postureFindingsSnapshot(['pendingMigrations' => $migrations]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings[0]->message)->toBe($message);
})->with([
    'one' => [['one'], '1 pending migration: one.'],
    'three' => [['one', 'two', 'three'], '3 pending migrations: one, two, three.'],
    'four' => [['one', 'two', 'three', 'four'], '4 pending migrations: one, two, three and 1 more.'],
]);

it('counts whole heartbeat minutes and warns only after the stale threshold', function () {
    $configuration = ExcubiaConfigurationData::defaults();
    $threshold = $configuration->schedulerHeartbeatStaleAfterMinutes;
    $atThreshold = (new LaravelSchedulerHeartbeatCheck)->run(postureFindingsSnapshot([
        'schedulerHeartbeatAt' => postureFindingsCollectedAt()->modify('-'.(($threshold + 1) * 60 - 1).' seconds'),
    ]), $configuration);
    $pastThreshold = (new LaravelSchedulerHeartbeatCheck)->run(postureFindingsSnapshot([
        'schedulerHeartbeatAt' => postureFindingsCollectedAt()->modify('-'.(($threshold + 1) * 60).' seconds'),
    ]), $configuration);

    expect($atThreshold->findings)->toBe([])
        ->and($pastThreshold->findings[0]->message)->toBe('The scheduler last ran '.($threshold + 1).' minutes ago.');
});

it('appends the config cache step to every session cookie fix', function () {
    $result = (new LaravelSessionSecurityCheck)->run(postureFindingsSnapshot([
        'isApplicationUrlHttps' => true,
        'isSessionCookieSecure' => false,
        'isSessionCookieHttpOnly' => false,
    ]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): string => $finding->fixHint, $result->findings))->toBe([
        'Set SESSION_SECURE_COOKIE=true so the cookie is only sent over https. Then run php artisan config:cache.',
        'Set session.http_only to true so JavaScript cannot read the session cookie. Then run php artisan config:cache.',
    ]);
});

it('reports each unwritable directory with its own fix', function () {
    $result = (new LaravelStorageCheck)->run(
        postureFindingsSnapshot(['unwritableDirectoryNames' => ['storage', 'bootstrap/cache']]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings[1])->toEqual(new FindingData(
        checkId: 'laravel-storage',
        severity: SeverityEnum::High,
        status: FindingStatusEnum::Fail,
        subject: 'bootstrap/cache',
        message: 'bootstrap/cache is not writable by the PHP process.',
        fixHint: 'Give the web server and queue users write access to bootstrap/cache (and its subdirectories).',
        evidenceUrl: 'https://laravel.com/docs/installation#directory-permissions',
        details: ['directory' => 'bootstrap/cache'],
    ));
});

it('names the missing production cache and its artisan command', function () {
    $result = (new LaravelProductionCachesCheck)->run(postureFindingsSnapshot([
        'isConfigurationCached' => false,
        'areRoutesCached' => false,
        'areEventsCached' => false,
    ]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): array => [$finding->subject, $finding->message, $finding->fixHint], $result->findings))->toBe([
        ['config-cache', 'Configuration cache is missing in production.', 'Run php artisan config:cache (or php artisan optimize) on deploy.'],
        ['route-cache', 'Route cache is missing in production.', 'Run php artisan route:cache (or php artisan optimize) on deploy.'],
        ['event-cache', 'Event cache is missing in production.', 'Run php artisan event:cache (or php artisan optimize) on deploy.'],
    ]);
});

it('warns about each development driver in production', function (string $component, string $driver, string $variable, string $documentation) {
    $result = (new LaravelProductionDriversCheck)->run(
        postureFindingsSnapshot(['driverNames' => [$component => $driver]]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings)->toEqual([new FindingData(
        checkId: 'laravel-production-drivers',
        severity: SeverityEnum::Medium,
        status: FindingStatusEnum::Warn,
        subject: $component.'-driver',
        message: 'The '.$component.' driver is '.$driver.' in production.',
        fixHint: 'Set '.$variable.' to a production driver, then run php artisan config:cache.',
        evidenceUrl: $documentation,
        details: ['component' => $component, 'driver' => $driver],
    )]);
})->with([
    'sync queue' => ['queue', 'sync', 'QUEUE_CONNECTION', 'https://laravel.com/docs/queues#driver-prerequisites'],
    'array cache' => ['cache', 'array', 'CACHE_STORE', 'https://laravel.com/docs/cache#configuration'],
    'null cache' => ['cache', 'null', 'CACHE_STORE', 'https://laravel.com/docs/cache#configuration'],
    'array session' => ['session', 'array', 'SESSION_DRIVER', 'https://laravel.com/docs/session#configuration'],
    'log mail' => ['mail', 'log', 'MAIL_MAILER', 'https://laravel.com/docs/mail#configuration'],
    'array mail' => ['mail', 'array', 'MAIL_MAILER', 'https://laravel.com/docs/mail#configuration'],
]);

it('accepts production drivers for every component', function () {
    $result = (new LaravelProductionDriversCheck)->run(
        postureFindingsSnapshot(['driverNames' => ['queue' => 'redis', 'cache' => 'redis', 'session' => 'database', 'mail' => 'smtp']]),
        ExcubiaConfigurationData::defaults(),
    );

    expect($result->findings)->toBe([]);
});

it('reads the backlog of database and redis queues and reports only queues past a limit', function (string $driver) {
    $configuration = ExcubiaConfigurationData::defaults();
    $result = (new LaravelQueueBacklogCheck)->run(postureFindingsSnapshot([
        'driverNames' => ['queue' => $driver],
        'queueBacklogs' => [
            ['queue' => 'default', 'pendingCount' => 1, 'oldestAgeMinutes' => $configuration->queueBacklogMaxOldestAgeMinutes],
            ['queue' => 'mail', 'pendingCount' => 1, 'oldestAgeMinutes' => $configuration->queueBacklogMaxOldestAgeMinutes + 1],
        ],
    ]), $configuration);

    expect($result->status)->toBe(FindingStatusEnum::Warn)
        ->and(array_map(static fn (FindingData $finding): string => $finding->message, $result->findings))->toBe([
            'Queue mail holds 1 pending job. The oldest has waited '.($configuration->queueBacklogMaxOldestAgeMinutes + 1).' minutes.',
        ]);
})->with(['database', 'redis']);

it('reports a silent worker only for a queue with pending jobs', function (string $driver) {
    $configuration = ExcubiaConfigurationData::defaults();
    $threshold = $configuration->queueWorkersStaleAfterMinutes;
    $staleSeenAt = postureFindingsCollectedAt()->modify('-'.(($threshold + 1) * 60).' seconds');
    $result = (new LaravelQueueWorkersCheck)->run(postureFindingsSnapshot([
        'driverNames' => ['queue' => $driver],
        'queueBacklogs' => [
            ['queue' => 'idle', 'pendingCount' => 0, 'oldestAgeMinutes' => null],
            ['queue' => 'fresh', 'pendingCount' => 3, 'oldestAgeMinutes' => 1],
            ['queue' => 'mail', 'pendingCount' => 2, 'oldestAgeMinutes' => 1],
        ],
        'queueWorkerHeartbeats' => [
            ['connection' => $driver, 'queue' => 'idle', 'lastSeenAt' => $staleSeenAt],
            ['connection' => $driver, 'queue' => 'unlisted', 'lastSeenAt' => $staleSeenAt],
            ['connection' => $driver, 'queue' => 'fresh', 'lastSeenAt' => postureFindingsCollectedAt()->modify('-'.(($threshold + 1) * 60 - 1).' seconds')],
            ['connection' => $driver, 'queue' => 'mail', 'lastSeenAt' => $staleSeenAt],
        ],
    ]), $configuration);

    expect($result->findings)->toEqual([new FindingData(
        checkId: 'laravel-queue-workers',
        severity: SeverityEnum::Medium,
        status: FindingStatusEnum::Warn,
        subject: 'mail',
        message: 'Queue mail has pending jobs and no worker has reported on it for '.($threshold + 1).' minutes.',
        fixHint: 'Start or restart a worker for this queue (php artisan queue:work '.$driver.' --queue=mail) and keep it running with Supervisor or your platform.',
        evidenceUrl: 'https://laravel.com/docs/queues#supervisor-configuration',
        details: ['connection' => $driver, 'queue' => 'mail', 'minutesSinceLastSeen' => $threshold + 1],
    )]);
})->with(['database', 'redis']);

it('tells how to bring a paused or an inactive Horizon back', function (string $status, string $fixHint) {
    $result = (new LaravelQueueWorkersCheck)->run(postureFindingsSnapshot([
        'isHorizonInstalled' => true,
        'horizonStatus' => ['status' => $status, 'processes' => 0, 'supervisors' => []],
    ]), ExcubiaConfigurationData::defaults());

    expect($result->findings[0]->fixHint)->toBe($fixHint);
})->with([
    'paused' => ['paused', 'Run php artisan horizon:continue.'],
    'inactive' => ['inactive', 'Start php artisan horizon and keep it running with Supervisor or your platform.'],
]);

it('reports the Reverb connect latency with no fix to apply', function () {
    $result = (new LaravelReverbCheck)->run(postureFindingsSnapshot([
        'reverb' => ['isBroadcastDriver' => true, 'isReachable' => true, 'latencyMs' => 1.5],
    ]), ExcubiaConfigurationData::defaults());

    expect($result->findings[0]->message)->toBe('The Reverb server answers (1.5 ms to connect).')
        ->and($result->findings[0]->fixHint)->toBe('');
});

it('reports the Octane server and a max_requests that never restarts workers', function (int $maxRequests, int $expectedFindings) {
    $result = (new LaravelOctaneConfigCheck)->run(postureFindingsSnapshot([
        'octane' => ['server' => 'swoole', 'maxRequests' => $maxRequests],
    ]), ExcubiaConfigurationData::defaults());

    expect($result->findings[0]->message)->toBe('Octane runs on swoole.')
        ->and($result->findings[0]->fixHint)->toBe('')
        ->and($result->findings)->toHaveCount($expectedFindings);

    if ($expectedFindings === 2) {
        expect($result->findings[1]->message)->toBe('octane.max_requests is '.$maxRequests.': Octane workers never restart, so a memory leak or stale state builds up until the worker crashes.');
    }
})->with([
    'zero' => [0, 2],
    'one' => [1, 1],
]);

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function postureFindingsPhpRuntime(array $overrides = []): array
{
    return [
        'sapi' => 'fpm-fcgi',
        'ageMinutes' => 7,
        'isOpcacheEnabled' => true,
        'hitRate' => 99.0,
        'memoryUsedPercent' => 50.0,
        'cachedScripts' => 1200,
        'isValidateTimestampsEnabled' => false,
        'isDisplayErrorsEnabled' => false,
        'isExposePhpEnabled' => false,
        'isLogErrorsEnabled' => true,
        ...$overrides,
    ];
}

const POSTURE_FINDINGS_PHP_SOURCE = 'Checked on the web SAPI (health endpoint snapshot, 7 minutes old).';

it('names the web SAPI snapshot in every OPcache finding', function () {
    $disabled = (new PhpOpcacheCheck)->run(postureFindingsSnapshot(['phpRuntime' => postureFindingsPhpRuntime(['isOpcacheEnabled' => false])]), ExcubiaConfigurationData::defaults());
    $strained = (new PhpOpcacheCheck)->run(postureFindingsSnapshot(['phpRuntime' => postureFindingsPhpRuntime([
        'isValidateTimestampsEnabled' => true,
        'hitRate' => 80.5,
        'memoryUsedPercent' => 95.5,
    ])]), ExcubiaConfigurationData::defaults());

    expect($disabled->findings[0]->message)->toBe('OPcache is disabled in production. '.POSTURE_FINDINGS_PHP_SOURCE)
        ->and(array_map(static fn (FindingData $finding): string => $finding->message, $strained->findings))->toBe([
            'opcache.validate_timestamps is on in production, so PHP checks every script for changes. '.POSTURE_FINDINGS_PHP_SOURCE,
            'The OPcache hit rate is 80.5 %, under 90 %. '.POSTURE_FINDINGS_PHP_SOURCE,
            '95.5 % of the OPcache memory is used, over 90 %. '.POSTURE_FINDINGS_PHP_SOURCE,
        ]);
});

it('warns about the OPcache hit rate under 90 % only', function (float $hitRate, array $expectedSubjects) {
    $result = (new PhpOpcacheCheck)->run(postureFindingsSnapshot(['phpRuntime' => postureFindingsPhpRuntime(['hitRate' => $hitRate])]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): string => $finding->subject, $result->findings))->toBe($expectedSubjects);
})->with([
    '89.5' => [89.5, ['opcache-hit-rate']],
    '90' => [90.0, []],
    '90.5' => [90.5, []],
]);

it('warns about OPcache memory over 90 % only', function (float $memoryUsedPercent, array $expectedSubjects) {
    $result = (new PhpOpcacheCheck)->run(postureFindingsSnapshot(['phpRuntime' => postureFindingsPhpRuntime(['memoryUsedPercent' => $memoryUsedPercent])]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): string => $finding->subject, $result->findings))->toBe($expectedSubjects);
})->with([
    '89.5' => [89.5, []],
    '90' => [90.0, []],
    '90.5' => [90.5, ['opcache-memory']],
]);

it('checks every production php.ini directive and names the snapshot', function () {
    $result = (new PhpProductionIniCheck)->run(postureFindingsSnapshot(['phpRuntime' => postureFindingsPhpRuntime([
        'isExposePhpEnabled' => true,
        'isLogErrorsEnabled' => false,
    ])]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): string => $finding->message, $result->findings))->toBe([
        'expose_php is on in production, so responses carry the PHP version. '.POSTURE_FINDINGS_PHP_SOURCE,
        'log_errors is off in production, so PHP errors are not logged. '.POSTURE_FINDINGS_PHP_SOURCE,
    ]);
});

/**
 * @return array{connection: string, isCacheConnection: bool, usedBytes: int|null, maxBytes: int|null, policy: string|null}
 */
function postureFindingsRedisMemory(string $connection, ?int $usedBytes, ?int $maxBytes, bool $isCacheConnection = false, ?string $policy = 'allkeys-lru'): array
{
    return ['connection' => $connection, 'isCacheConnection' => $isCacheConnection, 'usedBytes' => $usedBytes, 'maxBytes' => $maxBytes, 'policy' => $policy];
}

it('measures Redis memory in megabytes and whole percents of maxmemory', function () {
    $result = (new LaravelRedisMemoryCheck)->run(postureFindingsSnapshot(['redisMemory' => [
        postureFindingsRedisMemory('unbounded', 10_485_760_000, null),
        postureFindingsRedisMemory('busy', 1_233_468, 1_458_000),
        postureFindingsRedisMemory('warn', 80, 100),
        postureFindingsRedisMemory('full', 90, 100),
        postureFindingsRedisMemory('cache', 0, 1, true, 'noeviction'),
    ]]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): array => [$finding->severity, $finding->message, $finding->details], $result->findings))->toBe([
        [SeverityEnum::Low, 'Redis connection unbounded has no maxmemory limit, so it can grow until the server runs out of memory.', ['connection' => 'unbounded', 'usedMb' => 10000.0, 'maxMb' => null, 'policy' => 'allkeys-lru']],
        [SeverityEnum::Medium, 'Redis connection busy uses 84 % of its maxmemory.', ['connection' => 'busy', 'usedMb' => 1.18, 'maxMb' => 1.39, 'policy' => 'allkeys-lru']],
        [SeverityEnum::Medium, 'Redis connection warn uses 80 % of its maxmemory.', ['connection' => 'warn', 'usedMb' => 0.0, 'maxMb' => 0.0, 'policy' => 'allkeys-lru']],
        [SeverityEnum::High, 'Redis connection full uses 90 % of its maxmemory.', ['connection' => 'full', 'usedMb' => 0.0, 'maxMb' => 0.0, 'policy' => 'allkeys-lru']],
        [SeverityEnum::Low, 'Redis connection cache holds the cache with the noeviction policy, so writes fail once maxmemory is reached.', ['connection' => 'cache', 'usedMb' => 0.0, 'maxMb' => 0.0, 'policy' => 'noeviction']],
    ]);
});

/**
 * @return array{disk: string, isReachable: bool, count: int, newestAt: DateTimeImmutable|null, newestSizeBytes: int|null, previousSizeBytes: int|null}
 */
function postureFindingsBackupDestination(string $disk, int $ageSeconds, ?int $newestSizeBytes = 1000, ?int $previousSizeBytes = 1000): array
{
    return [
        'disk' => $disk,
        'isReachable' => true,
        'count' => 3,
        'newestAt' => postureFindingsCollectedAt()->modify('-'.$ageSeconds.' seconds'),
        'newestSizeBytes' => $newestSizeBytes,
        'previousSizeBytes' => $previousSizeBytes,
    ];
}

it('counts whole backup hours and fails a backup just past the age limit', function () {
    $configuration = ExcubiaConfigurationData::defaults();
    $limitSeconds = $configuration->backupsMaxAgeHours * 3600;
    $result = (new LaravelBackupsCheck)->run(postureFindingsSnapshot([
        'isBackupPackageInstalled' => true,
        'backupDestinations' => [
            postureFindingsBackupDestination('at-limit', $limitSeconds),
            postureFindingsBackupDestination('past-limit', $limitSeconds + 1, 10_485_760_000),
            postureFindingsBackupDestination('thirty-hours', 30 * 3600),
            postureFindingsBackupDestination('just-under-thirty', 30 * 3600 - 1),
            postureFindingsBackupDestination('size-unknown', 60, null, 1000),
        ],
    ]), $configuration);

    expect(array_map(static fn (FindingData $finding): array => [$finding->subject, $finding->message, $finding->details['ageHours'], $finding->details['sizeMb']], $result->findings))->toBe([
        ['past-limit', 'The newest backup on past-limit is 26 hours old; the limit is 26 hours.', 26, 10000.0],
        ['thirty-hours', 'The newest backup on thirty-hours is 30 hours old; the limit is 26 hours.', 30, 0.0],
        ['just-under-thirty', 'The newest backup on just-under-thirty is 29 hours old; the limit is 26 hours.', 29, 0.0],
    ]);
});

/**
 * @return array{provider: string, isWebhookSecretConfigured: bool, isWebhookRouteRegistered: bool, hasTestKeys: bool}
 */
function postureFindingsCashier(string $provider, bool $isHealthy): array
{
    return ['provider' => $provider, 'isWebhookSecretConfigured' => $isHealthy, 'isWebhookRouteRegistered' => $isHealthy, 'hasTestKeys' => ! $isHealthy];
}

/**
 * @return list<array{string, string, string, string|null}>
 */
function postureFindingsCashierRows(string $environment, array $cashier): array
{
    $result = (new LaravelCashierCheck)->run(postureFindingsSnapshot(['environment' => $environment, 'cashier' => $cashier]), ExcubiaConfigurationData::defaults());

    return array_map(static fn (FindingData $finding): array => [$finding->subject, $finding->message, $finding->fixHint, $finding->evidenceUrl], $result->findings);
}

it('names each Cashier provider with its own fixes and documentation', function () {
    $stripeUrl = 'https://laravel.com/docs/billing#handling-stripe-webhooks';
    $paddleUrl = 'https://laravel.com/docs/cashier-paddle#handling-paddle-webhooks';
    $routeFix = 'Keep Cashier\'s routes (no Cashier::ignoreRoutes()), or route the webhook to a controller that extends Cashier\'s WebhookController.';

    expect(postureFindingsCashierRows('production', [
        postureFindingsCashier('stripe', false),
        postureFindingsCashier('paddle', false),
        postureFindingsCashier('other', false),
    ]))->toBe([
        ['stripe.webhook-secret', 'Cashier (Stripe) has no webhook secret: Cashier skips the signature check, so anyone who knows the URL can post a forged webhook.', 'Set STRIPE_WEBHOOK_SECRET to the signing secret of your Stripe webhook endpoint.', $stripeUrl],
        ['stripe.keys', 'Cashier (Stripe) uses test keys in production: no real payment is taken.', 'Set STRIPE_KEY and STRIPE_SECRET to your live keys in production.', $stripeUrl],
        ['stripe.webhook-route', 'No route reaches the webhook controller of Cashier (Stripe): renewals, cancellations and failed payments never update your app.', $routeFix, $stripeUrl],
        ['paddle.webhook-secret', 'Cashier Paddle has no webhook secret: Cashier skips the signature check, so anyone who knows the URL can post a forged webhook.', 'Set PADDLE_WEBHOOK_SECRET to the secret key of your Paddle notification destination.', $paddleUrl],
        ['paddle.keys', 'Cashier Paddle uses test keys in production: no real payment is taken.', 'Set PADDLE_SANDBOX=false and use your live API key and client-side token in production.', $paddleUrl],
        ['paddle.webhook-route', 'No route reaches the webhook controller of Cashier Paddle: renewals, cancellations and failed payments never update your app.', $routeFix, $paddleUrl],
        ['other.webhook-secret', 'Cashier has no webhook secret: Cashier skips the signature check, so anyone who knows the URL can post a forged webhook.', '', null],
        ['other.keys', 'Cashier uses test keys in production: no real payment is taken.', '', null],
        ['other.webhook-route', 'No route reaches the webhook controller of Cashier: renewals, cancellations and failed payments never update your app.', $routeFix, null],
    ])->and(postureFindingsCashierRows('staging', [
        postureFindingsCashier('stripe', false),
        postureFindingsCashier('paddle', true),
        postureFindingsCashier('other', false),
    ]))->toBe([
        ['stripe.webhook-secret', 'Cashier (Stripe) has no webhook secret: Cashier skips the signature check of incoming webhooks.', 'Set STRIPE_WEBHOOK_SECRET to the signing secret of your Stripe webhook endpoint.', $stripeUrl],
        ['stripe.webhook-route', 'No route reaches the webhook controller of Cashier (Stripe): renewals, cancellations and failed payments never update your app.', $routeFix, $stripeUrl],
        ['paddle', 'Cashier Paddle webhooks are signed and routed.', '', null],
        ['other.webhook-secret', 'Cashier has no webhook secret: Cashier skips the signature check of incoming webhooks.', '', null],
        ['other.webhook-route', 'No route reaches the webhook controller of Cashier: renewals, cancellations and failed payments never update your app.', $routeFix, null],
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function postureFindingsSanctum(array $overrides = []): array
{
    return [
        'provider' => 'sanctum',
        'expirationMinutes' => 60,
        'hasStatefulWildcard' => false,
        'isStatefulEmpty' => false,
        'tokenCount' => 4,
        'nonExpiringTokenCount' => 0,
        'staleTokenCount' => 0,
        'neverUsedTokenCount' => 0,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function postureFindingsPassport(array $overrides = []): array
{
    return [
        'provider' => 'passport',
        'hasKeys' => true,
        'isPrivateKeyTooOpen' => false,
        'accessTokenLifetimeMinutes' => 30 * 24 * 60,
        'refreshTokenLifetimeMinutes' => 366 * 24 * 60,
        'personalAccessTokenLifetimeMinutes' => 366 * 24 * 60,
        'personalAccessClientCount' => 1,
        ...$overrides,
    ];
}

/**
 * @param  list<array<string, mixed>>  $apiTokens
 * @return list<string>
 */
function postureFindingsApiTokenMessages(array $apiTokens): array
{
    $result = (new LaravelApiTokensCheck)->run(postureFindingsSnapshot(['apiTokens' => $apiTokens]), ExcubiaConfigurationData::defaults());

    return array_map(static fn (FindingData $finding): string => $finding->message, $result->findings);
}

it('counts the Sanctum tokens without an expiry and the stale ones', function () {
    expect(postureFindingsApiTokenMessages([
        postureFindingsSanctum(['expirationMinutes' => null, 'nonExpiringTokenCount' => 1, 'staleTokenCount' => 1]),
        postureFindingsSanctum(['expirationMinutes' => null, 'nonExpiringTokenCount' => 2, 'staleTokenCount' => 2, 'neverUsedTokenCount' => 1]),
        postureFindingsSanctum(['expirationMinutes' => null, 'nonExpiringTokenCount' => null]),
    ]))->toBe([
        'Sanctum tokens never expire: sanctum.expiration is null, and 1 token has no expires_at. A leaked token works until it is revoked.',
        '1 Sanctum token has not been used for 90 days or more (0 never used): forgotten tokens are credentials nobody watches.',
        'Sanctum tokens never expire: sanctum.expiration is null, and 2 tokens have no expires_at. A leaked token works until it is revoked.',
        '2 Sanctum tokens have not been used for 90 days or more (1 never used): forgotten tokens are credentials nobody watches.',
        'Sanctum tokens never expire: sanctum.expiration is null. A leaked token works until it is revoked.',
    ]);
});

it('summarises healthy Sanctum and Passport setups without a fix', function () {
    $result = (new LaravelApiTokensCheck)->run(postureFindingsSnapshot(['apiTokens' => [
        postureFindingsSanctum(),
        postureFindingsPassport(),
        postureFindingsPassport(['personalAccessClientCount' => 2, 'keySource' => 'environment']),
    ]]), ExcubiaConfigurationData::defaults());

    expect(array_map(static fn (FindingData $finding): array => [$finding->message, $finding->fixHint], $result->findings))->toBe([
        ['Sanctum tokens expire after 60 minutes; 4 active.', ''],
        ['Passport keys are in place and token lifetimes are bounded; 1 personal access client.', ''],
        ['Passport keys are in place and token lifetimes are bounded; 2 personal access clients. Passport loads its keys from environment.', ''],
    ]);
});

it('flags each Passport token lifetime just past its limit', function (string $lifetime, string $label) {
    expect(postureFindingsApiTokenMessages([postureFindingsPassport([$lifetime => postureFindingsPassport()[$lifetime] + 1])]))->toBe([
        'Passport '.$label.' live very long (access tokens over 30 days, refresh and personal access tokens over a year): a leaked token stays valid.',
    ]);
})->with([
    'access' => ['accessTokenLifetimeMinutes', 'access tokens'],
    'refresh' => ['refreshTokenLifetimeMinutes', 'refresh tokens'],
    'personal access' => ['personalAccessTokenLifetimeMinutes', 'personal access tokens'],
]);
