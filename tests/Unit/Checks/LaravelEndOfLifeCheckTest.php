<?php

declare(strict_types=1);

use Qiick\Excubia\Checks\LaravelEndOfLifeCheck;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Services\EndOfLifeApiService;
use Qiick\Excubia\Services\ResponseCacheService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;

function laravelEndOfLifeCheck(bool $offline = false): LaravelEndOfLifeCheck
{
    $directory = sys_get_temp_dir().'/excubia-laravel-eol-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([
        'https://endoflife.date/api/laravel.json' => [
            ['cycle' => '13', 'eol' => '2028-03-17', 'support' => '2027-09-17', 'lts' => false],
            ['cycle' => '10', 'eol' => '2025-02-04', 'support' => '2024-08-06', 'lts' => false],
            ['cycle' => '12', 'eol' => '2026-12-01', 'support' => '2026-02-01', 'lts' => false],
        ],
    ]);

    return new LaravelEndOfLifeCheck(
        new EndOfLifeApiService($client, new ResponseCacheService($directory, 24, $offline, false)),
        new DateTimeImmutable('2026-10-31', new DateTimeZone('UTC')),
    );
}

function laravelSnapshot(?string $version): ProjectSnapshotData
{
    return new ProjectSnapshotData('8.3.0.0', $version, [], [], null);
}

it('skips when laravel/framework is not locked', function () {
    $result = laravelEndOfLifeCheck()->run(laravelSnapshot(null), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Skipped);
});

it('fails when security fixes have ended', function () {
    $result = laravelEndOfLifeCheck()->run(laravelSnapshot('v10.48.22'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Fail)
        ->and($result->findings[0]->severity)->toBe(SeverityEnum::Critical)
        ->and($result->findings[0]->fixHint)->toBe('Upgrade to Laravel 11; security fixes for your version end 2025-02-04.');
});

it('warns when bug fixes have ended and names the next major', function () {
    $result = laravelEndOfLifeCheck()->run(laravelSnapshot('v12.0.0'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Warn)
        ->and($result->findings[0]->severity)->toBe(SeverityEnum::Medium)
        ->and($result->findings[0]->fixHint)->toContain('Laravel 13');
});

it('skips when the locked version has no matching cycle', function () {
    $missing = laravelEndOfLifeCheck()->run(laravelSnapshot('dev-main'), ExcubiaConfigurationData::defaults());
    $unknown = laravelEndOfLifeCheck()->run(laravelSnapshot('v9.0.0'), ExcubiaConfigurationData::defaults());

    expect($missing->status)->toBe(FindingStatusEnum::Skipped)
        ->and($unknown->findings[0]->message)->toContain('No end-of-life cycle');
});

it('passes for a supported release and skips when the source is down', function () {
    $supported = laravelEndOfLifeCheck()->run(laravelSnapshot('v13.1.0'), ExcubiaConfigurationData::defaults());
    $offline = laravelEndOfLifeCheck(offline: true)->run(laravelSnapshot('v13.1.0'), ExcubiaConfigurationData::defaults());

    expect($supported->status)->toBe(FindingStatusEnum::Pass)
        ->and($offline->status)->toBe(FindingStatusEnum::Skipped);
});

it('puts the matched cycle and its support end dates in details', function () {
    $failed = laravelEndOfLifeCheck()->run(laravelSnapshot('v10.48.22'), ExcubiaConfigurationData::defaults());
    $warned = laravelEndOfLifeCheck()->run(laravelSnapshot('v12.0.0'), ExcubiaConfigurationData::defaults());

    expect($failed->findings[0]->details)->toBe(['cycle' => '10', 'securitySupportEndsOn' => '2025-02-04', 'activeSupportEndsOn' => '2024-08-06'])
        ->and($warned->findings[0]->details)->toBe(['cycle' => '12', 'securitySupportEndsOn' => '2026-12-01', 'activeSupportEndsOn' => '2026-02-01']);
});

/**
 * Runs the check for Laravel 11 against one cycle on 2026-10-31, given as a
 * date with a time of day so the check must truncate it to midnight UTC.
 */
function laravelEndOfLifeForCycle(?string $securitySupportEndsOn, ?string $activeSupportEndsOn, string $lockedVersion = 'v11.2.0'): CheckResultData
{
    $client = new FakeHttpClient([
        'https://endoflife.date/api/laravel.json' => [
            ['cycle' => '11', 'eol' => $securitySupportEndsOn ?? false, 'support' => $activeSupportEndsOn ?? false, 'lts' => false],
        ],
    ]);
    $check = new LaravelEndOfLifeCheck(
        new EndOfLifeApiService($client, new ResponseCacheService(null, 24, false, true)),
        new DateTimeImmutable('2026-10-31 00:30:00', new DateTimeZone('UTC')),
    );

    return $check->run(laravelSnapshot($lockedVersion), ExcubiaConfigurationData::defaults());
}

it('keeps a cycle supported through the day its support ends', function () {
    $securityEndsToday = laravelEndOfLifeForCycle('2026-10-31', '2026-01-01');
    $bugFixesEndToday = laravelEndOfLifeForCycle('2028-10-31', '2026-10-31');

    expect($securityEndsToday->findings[0]->status)->toBe(FindingStatusEnum::Warn)
        ->and($bugFixesEndToday->findings)->toBe([]);
});

it('warns when only one kind of support is ending', function (?string $securitySupportEndsOn, ?string $activeSupportEndsOn, int $expectedFindings) {
    $result = laravelEndOfLifeForCycle($securitySupportEndsOn, $activeSupportEndsOn);

    expect($result->findings)->toHaveCount($expectedFindings);

    if ($expectedFindings === 1) {
        expect($result->findings[0]->message)->toBe('Bug fixes ended or security fixes end within '.ExcubiaConfigurationData::defaults()->laravelWarnDaysBeforeEndOfLife.' days.');
    }
})->with([
    'bug fixes ended' => ['2028-10-31', '2026-10-30', 1],
    'no bug fix end date' => ['2028-10-31', null, 0],
]);

it('warns from the last day of the security warning window', function (int $daysPastWindow, int $expectedFindings) {
    // Computed here, not in the dataset: datasets load before the mutation tool swaps in a mutant.
    $days = ExcubiaConfigurationData::defaults()->laravelWarnDaysBeforeEndOfLife + $daysPastWindow;
    $securitySupportEndsOn = (new DateTimeImmutable('2026-10-31'))->modify('+'.$days.' days')->format('Y-m-d');

    expect(laravelEndOfLifeForCycle($securitySupportEndsOn, '2027-12-31')->findings)->toHaveCount($expectedFindings);
})->with([
    'last warning day' => [0, 1],
    'the day after' => [1, 0],
]);

it('names an unknown security end when the cycle has no end date', function () {
    $result = laravelEndOfLifeForCycle(null, '2026-01-01');

    expect($result->findings[0]->fixHint)->toBe('Upgrade to Laravel 12; security fixes for your version end an unknown date.');
});

it('skips a version without a major number without a PHP warning', function () {
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });

    try {
        $result = laravelEndOfLifeForCycle('2028-10-31', '2027-10-31', 'dev-main');
    } finally {
        restore_error_handler();
    }

    expect($result->status)->toBe(FindingStatusEnum::Skipped);
});

it('compares an end time of day with the start of today', function () {
    $result = laravelEndOfLifeForCycle('2026-10-30T23:59:30+00:00', '2026-01-01');

    expect($result->findings[0]->status)->toBe(FindingStatusEnum::Fail);
});
