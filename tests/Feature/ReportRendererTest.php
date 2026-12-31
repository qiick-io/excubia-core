<?php

declare(strict_types=1);

use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\HealthReportData;
use Qiick\Excubia\Data\ReportComparisonData;
use Qiick\Excubia\Data\UpgradeStepData;
use Qiick\Excubia\Data\UpgradeStepPackageData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Enums\UpgradeStepKindEnum;
use Qiick\Excubia\Renderers\JsonReportRenderer;
use Qiick\Excubia\Renderers\MarkdownReportRenderer;
use Qiick\Excubia\Renderers\TableReportRenderer;

it('prints the spec summary line', function () {
    $findings = [];

    foreach ([
        [3, SeverityEnum::Critical],
        [2, SeverityEnum::High],
        [5, SeverityEnum::Medium],
        [1, SeverityEnum::Low],
    ] as [$count, $severity]) {
        for ($index = 0; $index < $count; $index++) {
            $findings[] = new FindingData(
                checkId: 'php-eol',
                severity: $severity,
                status: FindingStatusEnum::Fail,
                subject: 'php',
                message: 'Finding.',
                fixHint: 'Upgrade.',
                evidenceUrl: null,
                advisoryId: 'GHSA-hidden',
            );
        }
    }

    $report = new HealthReportData([
        CheckResultData::fromFindings('php-eol', 'PHP end of life', $findings),
    ], []);

    expect($report->summaryLine())->toBe('3 critical · 2 high · 5 medium · 1 low');
});

it('matches the table, json, and markdown golden files', function () {
    $report = new HealthReportData(
        checkResults: [
            CheckResultData::fromFindings('php-eol', 'PHP end of life', [
                new FindingData('php-eol', SeverityEnum::Critical, FindingStatusEnum::Fail, 'php', 'Security support ended.', 'Upgrade PHP to 8.3 (supported until 2027-12-31).', null, 'GHSA-hidden'),
                new FindingData('php-eol', SeverityEnum::Info, FindingStatusEnum::Pass, 'php', 'Supported.', '', null),
            ]),
            CheckResultData::fromFindings('composer-advisories', 'Known vulnerabilities (Composer)', [
                new FindingData('composer-advisories', SeverityEnum::High, FindingStatusEnum::Warn, 'vendor/package', 'Known vulnerability.', 'Update vendor/package.', 'https://example.test/advisory'),
            ]),
        ],
        upgradeSteps: [
            new UpgradeStepData(1, 'Upgrade PHP first.', UpgradeStepKindEnum::PhpEol, null, [new UpgradeStepPackageData('php', 'composer', '8.1.0', null)]),
        ],
    );

    expect((new TableReportRenderer)->render($report))->toBe(file_get_contents(dirname(__DIR__).'/Fixtures/Reports/summary.txt'))
        ->and((new JsonReportRenderer)->render($report))->toBe(file_get_contents(dirname(__DIR__).'/Fixtures/Reports/summary.json'))
        ->and((new MarkdownReportRenderer)->render($report))->toBe(file_get_contents(dirname(__DIR__).'/Fixtures/Reports/summary.md'));
});

it('colours a severity heading only when asked', function () {
    $report = new HealthReportData([
        CheckResultData::fromFindings('php-eol', 'PHP end of life', [
            new FindingData('php-eol', SeverityEnum::Critical, FindingStatusEnum::Fail, 'php', 'Security support ended.', 'Upgrade.', null),
        ]),
    ], []);

    expect((new TableReportRenderer(true))->render($report))->toContain("\033[31mCritical\033[0m")
        ->and((new TableReportRenderer(false))->render($report))->not->toContain("\033[");
});

it('separates the comparison line and keeps issues after a passed check in both text formats', function () {
    $report = new HealthReportData(
        checkResults: [
            CheckResultData::fromFindings('composer-advisories', 'Known vulnerabilities', [
                new FindingData('composer-advisories', SeverityEnum::High, FindingStatusEnum::Pass, 'vendor/supported', 'No advisory.', '', null),
                new FindingData('composer-advisories', SeverityEnum::High, FindingStatusEnum::Warn, 'vendor/outdated', 'Advisory found.', 'Upgrade.', null),
            ]),
            CheckResultData::fromFindings('composer-stale', 'Stale packages', [
                new FindingData('composer-stale', SeverityEnum::Medium, FindingStatusEnum::Warn, 'vendor/stale', 'Package is stale.', 'Replace it.', null),
            ]),
        ],
        upgradeSteps: [],
        comparison: new ReportComparisonData(false, 'revision', 14, null),
    );

    expect((new MarkdownReportRenderer)->render($report))->toBe(
        "# Excubia\n\n0 critical · 1 high · 1 medium · 0 low\n\n"
        ."includeDev=false · Collector revision revision · Next Laravel major 14 · Oldest Packagist fetch unavailable\n\n"
        ."## High\n\n- **vendor/outdated** — Advisory found.\n  - Upgrade.\n\n"
        ."## Medium\n\n- **vendor/stale** — Package is stale.\n  - Replace it.\n\n"
        ."## Upgrade plan\n\nNone.\n",
    )->and((new TableReportRenderer)->render($report))->toBe(
        "0 critical · 1 high · 1 medium · 0 low\n\n"
        ."includeDev=false · Collector revision revision · Next Laravel major 14 · Oldest Packagist fetch unavailable\n\n"
        ."High\n\nvendor/outdated\n  Advisory found.\n  Upgrade.\n\n"
        ."Medium\n\nvendor/stale\n  Package is stale.\n  Replace it.\n\n"
        ."Upgrade plan\nNone.\n",
    );
});
