<?php

declare(strict_types=1);

use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;

it('ships the spec defaults', function () {
    $configuration = ExcubiaConfigurationData::defaults();

    expect($configuration->failOnSeverity)->toBe(SeverityEnum::High)
        ->and($configuration->isDevelopmentDependencyIncluded)->toBeTrue()
        ->and($configuration->staleAfterMonths)->toBe(24)
        ->and($configuration->phpWarnDaysBeforeEndOfLife)->toBe(180)
        ->and($configuration->laravelWarnDaysBeforeEndOfLife)->toBe(180)
        ->and($configuration->isNodeEndOfLifeCheckEnabled)->toBeTrue()
        ->and($configuration->ignoreRules)->toBe([])
        ->and($configuration->cacheDirectory)->toBeNull()
        ->and($configuration->cacheTtlHours)->toBe(24);
});

it('rejects an ignore rule without a reason', function () {
    expect(fn () => new ExcubiaConfigurationData(
        failOnSeverity: SeverityEnum::High,
        isDevelopmentDependencyIncluded: true,
        staleAfterMonths: 24,
        phpWarnDaysBeforeEndOfLife: 180,
        laravelWarnDaysBeforeEndOfLife: 180,
        isNodeEndOfLifeCheckEnabled: true,
        ignoreRules: [[
            'checkId' => 'php-eol',
            'subject' => 'php',
            'reason' => '',
        ]],
        cacheDirectory: null,
        cacheTtlHours: 24,
    ))->toThrow(InvalidConfigurationException::class);
});

it('rejects an unknown ignore rule key', function () {
    expect(fn () => new ExcubiaConfigurationData(
        failOnSeverity: SeverityEnum::High,
        isDevelopmentDependencyIncluded: true,
        staleAfterMonths: 24,
        phpWarnDaysBeforeEndOfLife: 180,
        laravelWarnDaysBeforeEndOfLife: 180,
        isNodeEndOfLifeCheckEnabled: true,
        ignoreRules: [[
            'checkId' => 'php-eol',
            'subject' => 'php',
            'reason' => 'Temporary',
            'note' => 'nope',
        ]],
        cacheDirectory: null,
        cacheTtlHours: 24,
    ))->toThrow(InvalidConfigurationException::class, 'Unknown ignore rule key [note].');
});

it('accepts inclusive settings limits without changing the configured values', function () {
    $limits = [
        'staleAfterMonths' => 1,
        'phpWarnDaysBeforeEndOfLife' => 0,
        'laravelWarnDaysBeforeEndOfLife' => 0,
        'schedulerHeartbeatStaleAfterMinutes' => 1,
        'queueWorkersStaleAfterMinutes' => 1,
        'backupsMaxAgeHours' => 1,
        'schedulerLateAfterMinutes' => 1,
        'failedJobHighSeverityAfterHours' => 1,
        'diskSpaceWarnAtPercentUsed' => 100,
        'diskSpaceFailAtPercentUsed' => 100,
        'databaseConnectionsWarnAt' => 1,
        'databaseConnectionsFailAt' => 1,
        'databaseSizeWarnAtMb' => 1,
        'redisMemoryWarnAtPercentUsed' => 100,
        'redisMemoryFailAtPercentUsed' => 100,
        'queueBacklogMaxOldestAgeMinutes' => 1,
        'queueBacklogMaxPendingJobs' => 1,
        'cacheTtlHours' => 0,
        'heartbeatIntervalMinutes' => 1,
        'pushRuntimeIntervalMinutes' => 30,
    ];
    $defaults = get_object_vars(ExcubiaConfigurationData::defaults());
    $configuration = new ExcubiaConfigurationData(...array_replace($defaults, $limits));

    expect(array_intersect_key(get_object_vars($configuration), $limits))->toEqual($limits);
});

it('rejects each missing required ignore rule field', function (string $field) {
    $defaults = get_object_vars(ExcubiaConfigurationData::defaults());
    $rule = ['checkId' => 'php-eol', 'subject' => 'php', 'reason' => 'Upgrade scheduled'];
    unset($rule[$field]);

    expect(fn () => new ExcubiaConfigurationData(...array_replace($defaults, ['ignoreRules' => [$rule]])))
        ->toThrow(InvalidConfigurationException::class, 'Every ignore rule needs a non-empty '.$field.'.');
})->with(['checkId', 'subject', 'reason']);

it('checks every matching ignore rule and applies its inclusive expiry on the UTC date', function () {
    $defaults = get_object_vars(ExcubiaConfigurationData::defaults());
    $finding = new FindingData('php-eol', SeverityEnum::High, FindingStatusEnum::Fail, 'php', 'Support ended.', '', null);
    $rules = [
        ['checkId' => 'node-eol', 'subject' => 'node', 'reason' => 'Separate upgrade'],
        ['checkId' => 'php-eol', 'subject' => 'php', 'reason' => 'Previous plan', 'until' => '2026-10-30'],
        ['checkId' => 'php-eol', 'subject' => 'php', 'reason' => 'Current plan', 'until' => '2026-10-31'],
    ];
    $configuration = new ExcubiaConfigurationData(...array_replace($defaults, ['ignoreRules' => $rules]));
    $lastActiveDay = new DateTimeImmutable('2026-11-01T00:30:00+02:00');
    $firstExpiredDay = new DateTimeImmutable('2026-10-31T23:30:00-02:00');

    expect($configuration->isIgnored($finding, $lastActiveDay))->toBeTrue()
        ->and($configuration->expiredIgnoreWarnings([$finding], $lastActiveDay))->toBe([])
        ->and($configuration->isIgnored($finding, $firstExpiredDay))->toBeFalse()
        ->and($configuration->expiredIgnoreWarnings([$finding], $firstExpiredDay))->toBe([
            'Ignore rule for php-eol on php expired on 2026-10-30. The finding is active again. Reason was: Previous plan',
            'Ignore rule for php-eol on php expired on 2026-10-31. The finding is active again. Reason was: Current plan',
        ]);
});
