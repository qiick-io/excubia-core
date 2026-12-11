<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Qiick\Excubia\Checks\LaravelSchedulerHeartbeatCheck;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Laravel\LaravelPostureService;

/**
 * The `laravel-scheduler-heartbeat` finding about `excubia:push` (#219), for
 * the app's schedule as it stands, with or without an excubia-app URL.
 */
function pushScheduleFinding(bool $isAppUrlSet = true): ?FindingData
{
    putenv($isAppUrlSet ? 'EXCUBIA_APP_URL=https://excubia.example.test/' : 'EXCUBIA_APP_URL');

    try {
        $posture = (new LaravelPostureService)->collect(app());
    } finally {
        putenv('EXCUBIA_APP_URL');
    }

    $snapshot = (new ProjectSnapshotData(null, null, [], [], null))->withLaravelPosture($posture);
    $findings = (new LaravelSchedulerHeartbeatCheck)->run($snapshot, ExcubiaConfigurationData::defaults())->findings;

    return collect($findings)->firstWhere('subject', 'excubia:push');
}

it('does not warn when excubia:push is scheduled daily', function () {
    app(Schedule::class)->command('excubia:push')->daily();

    expect(pushScheduleFinding())->toBeNull();
});

it('accepts a schedule more frequent than daily', function () {
    app(Schedule::class)->command('excubia:push')->hourly();

    expect(pushScheduleFinding())->toBeNull();
});

it('warns with the line to add when excubia:push is not scheduled', function () {
    app(Schedule::class)->command('excubia:push-runtime')->everyMinute();

    $finding = pushScheduleFinding();

    expect($finding?->severity->value)->toBe('medium')
        ->and($finding?->fixHint)->toBe("Add Schedule::command('excubia:push')->daily(); to routes/console.php.")
        ->and($finding?->details)->toBe([]);
});

it('warns when excubia:push runs less than once a day', function () {
    app(Schedule::class)->command('excubia:push')->weekly();

    expect(pushScheduleFinding())->not->toBeNull();
});

it('does not warn when no excubia-app URL is configured', function () {
    expect(pushScheduleFinding(isAppUrlSet: false))->toBeNull();
});
