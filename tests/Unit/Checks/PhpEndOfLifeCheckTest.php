<?php

declare(strict_types=1);

use Qiick\Excubia\Checks\PhpEndOfLifeCheck;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Services\EndOfLifeApiService;
use Qiick\Excubia\Services\ResponseCacheService;
use Qiick\Excubia\Tests\Support\FakeHttpClient;

function phpEndOfLifeCheck(array $cycles, bool $offline = false): PhpEndOfLifeCheck
{
    $directory = sys_get_temp_dir().'/excubia-php-eol-'.bin2hex(random_bytes(4));
    $client = new FakeHttpClient([
        'https://endoflife.date/api/php.json' => $cycles,
    ]);

    return new PhpEndOfLifeCheck(
        new EndOfLifeApiService($client, new ResponseCacheService($directory, 24, $offline, false)),
        new DateTimeImmutable('2026-10-31', new DateTimeZone('UTC')),
    );
}

function phpCycles(): array
{
    return [
        ['cycle' => '8.4', 'releaseDate' => '2024-11-21', 'eol' => '2028-12-31', 'support' => '2026-12-31', 'lts' => false],
        ['cycle' => '8.2', 'releaseDate' => '2022-12-08', 'eol' => '2026-12-31', 'support' => '2024-12-31', 'lts' => false],
        ['cycle' => '8.1', 'releaseDate' => '2021-11-25', 'eol' => '2025-12-31', 'support' => '2023-11-25', 'lts' => false],
    ];
}

function phpSnapshot(?string $phpVersion): ProjectSnapshotData
{
    return new ProjectSnapshotData($phpVersion, null, [], [], null);
}

it('fails when security support has ended', function () {
    $result = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('8.1.32.0'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Fail)
        ->and($result->findings[0]->severity)->toBe(SeverityEnum::Critical)
        ->and($result->findings[0]->fixHint)->toBe('Upgrade PHP to 8.4 (supported until 2028-12-31).');
});

it('warns when active support has ended and security support is close', function () {
    $result = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('8.2.0.0'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Warn)
        ->and($result->findings[0]->severity)->toBe(SeverityEnum::Medium)
        ->and($result->findings[0]->message)->toContain('2026-12-31');
});

it('passes when the release is supported', function () {
    $result = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('8.4.1.0'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Pass)
        ->and($result->findings)->toBe([]);
});

it('skips when PHP is not declared or the data source is down', function () {
    $missing = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot(null), ExcubiaConfigurationData::defaults());
    $offline = phpEndOfLifeCheck(phpCycles(), offline: true)->run(phpSnapshot('8.4.1.0'), ExcubiaConfigurationData::defaults());

    expect($missing->status)->toBe(FindingStatusEnum::Skipped)
        ->and($offline->status)->toBe(FindingStatusEnum::Skipped);
});

it('skips when no cycle matches', function () {
    $result = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('7.4.0.0'), ExcubiaConfigurationData::defaults());

    expect($result->status)->toBe(FindingStatusEnum::Skipped)
        ->and($result->findings[0]->message)->toContain('No end-of-life cycle');
});

it('puts the matched cycle and its support end dates in details', function () {
    $failed = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('8.1.32.0'), ExcubiaConfigurationData::defaults());
    $warned = phpEndOfLifeCheck(phpCycles())->run(phpSnapshot('8.2.0.0'), ExcubiaConfigurationData::defaults());

    expect($failed->findings[0]->details)->toBe(['cycle' => '8.1', 'securitySupportEndsOn' => '2025-12-31', 'activeSupportEndsOn' => '2023-11-25'])
        ->and($warned->findings[0]->details)->toBe(['cycle' => '8.2', 'securitySupportEndsOn' => '2026-12-31', 'activeSupportEndsOn' => '2024-12-31']);
});

/**
 * Runs the check for PHP 8.2 on 2026-10-31 at 00:30 UTC, so the check must
 * truncate today to midnight before it compares support end dates.
 *
 * @param  list<array<string, mixed>>  $cycles
 */
function phpEndOfLifeForCycles(array $cycles, string $phpVersion = '8.2.10'): CheckResultData
{
    $check = new PhpEndOfLifeCheck(
        new EndOfLifeApiService(new FakeHttpClient(['https://endoflife.date/api/php.json' => $cycles]), new ResponseCacheService(null, 24, false, true)),
        new DateTimeImmutable('2026-10-31 00:30:00', new DateTimeZone('UTC')),
    );

    return $check->run(phpSnapshot($phpVersion), ExcubiaConfigurationData::defaults());
}

/**
 * @return array{cycle: string, eol: string|false, support: string|false, lts: false}
 */
function phpEndOfLifeCycle(string $cycle, string|false $securitySupportEndsOn, string|false $activeSupportEndsOn = '2024-12-31'): array
{
    return ['cycle' => $cycle, 'eol' => $securitySupportEndsOn, 'support' => $activeSupportEndsOn, 'lts' => false];
}

function phpEndOfLifeDaysFromToday(int $days): string
{
    return (new DateTimeImmutable('2026-10-31'))->modify('+'.$days.' days')->format('Y-m-d');
}

it('fails PHP from the first moment after the security end and recommends a cycle supported today', function () {
    $endedLastNight = phpEndOfLifeForCycles([phpEndOfLifeCycle('8.2', '2026-10-30T23:59:30+00:00'), phpEndOfLifeCycle('8.4', '2026-10-31')]);
    $endsToday = phpEndOfLifeForCycles([phpEndOfLifeCycle('8.2', '2026-10-31')]);

    expect($endedLastNight->findings[0]->status)->toBe(FindingStatusEnum::Fail)
        ->and($endedLastNight->findings[0]->fixHint)->toBe('Upgrade PHP to 8.4 (supported until 2026-10-31).')
        ->and($endsToday->findings[0]->status)->toBe(FindingStatusEnum::Warn)
        ->and($endsToday->findings[0]->message)->toBe('Active support ended. Security support ends 2026-10-31.');
});

it('warns only when active support ended and security support ends soon', function (string|false $securitySupportEndsOn, string|false $activeSupportEndsOn, int $expectedFindings) {
    expect(phpEndOfLifeForCycles([phpEndOfLifeCycle('8.2', $securitySupportEndsOn, $activeSupportEndsOn)])->findings)->toHaveCount($expectedFindings);
})->with([
    'both, on the last warning day' => [phpEndOfLifeDaysFromToday(180), '2026-10-30', 1],
    'security ends the day after the warning window' => [phpEndOfLifeDaysFromToday(181), '2026-10-30', 0],
    'active support ends today' => [phpEndOfLifeDaysFromToday(10), '2026-10-31', 0],
    'active support continues' => [phpEndOfLifeDaysFromToday(10), '2027-01-01', 0],
    'no active support end' => [phpEndOfLifeDaysFromToday(10), false, 0],
]);

it('recommends a cycle without an end date and falls back when every cycle ended', function () {
    $openEnded = phpEndOfLifeForCycles([phpEndOfLifeCycle('8.2', '2026-01-01'), phpEndOfLifeCycle('8.4', '2028-12-31'), phpEndOfLifeCycle('8.5', false)]);
    $allEnded = phpEndOfLifeForCycles([phpEndOfLifeCycle('8.1', '2025-12-31'), phpEndOfLifeCycle('8.2', '2026-01-01')]);

    expect($openEnded->findings[0]->fixHint)->toBe('Upgrade PHP to 8.5 (supported until a later date).')
        ->and($allEnded->findings[0]->fixHint)->toBe('Upgrade PHP to a supported release.');
});

it('skips a PHP version without a minor number without a PHP warning', function () {
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, 0, $severity);
    });

    try {
        $result = phpEndOfLifeForCycles([phpEndOfLifeCycle('8.2', '2028-12-31')], '8');
    } finally {
        restore_error_handler();
    }

    expect($result->status)->toBe(FindingStatusEnum::Skipped);
});
