<?php

declare(strict_types=1);

use Qiick\Excubia\Checks\LaravelDatabaseCheck;
use Qiick\Excubia\Checks\LaravelDebugModeCheck;
use Qiick\Excubia\Checks\LaravelDevPackagesCheck;
use Qiick\Excubia\Checks\LaravelFailedJobsCheck;
use Qiick\Excubia\Checks\LaravelPendingMigrationsCheck;
use Qiick\Excubia\Checks\LaravelSchedulerHeartbeatCheck;
use Qiick\Excubia\Checks\LaravelSessionSecurityCheck;
use Qiick\Excubia\Checks\LaravelStorageCheck;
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
