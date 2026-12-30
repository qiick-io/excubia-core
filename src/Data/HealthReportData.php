<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

use DateTimeImmutable;
use Qiick\Excubia\Enums\ExitCodeEnum;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;

/**
 * The document renderers and the exit-code rule share.
 *
 * `schemaVersion` is always 1 for this milestone. Ignore rules are applied
 * by `withoutIgnoredFindings` before `exitCodeFor` is called. Upgrade steps
 * are kept as given; the upgrade-plan service rebuilds them from the
 * findings that remain. `generatedAt`, `excubiaVersion` and `project` are
 * set by the runner; a hand-built report may leave them null, and the JSON
 * renderer then omits them (optional fields, schema version 1).
 * `release` is set by the commands (`ReleaseService`) and `deployedAt` by
 * `excubia push --deploy`; both are optional and omitted when null.
 * `javascriptLockfile` names the JavaScript lockfile the npm checks read
 * (#21), set by the runner and omitted when the project has none.
 * `schedule` is the app's schedule inventory (#146), set by the runner from
 * the Laravel posture of the Artisan commands; the standalone CLI cannot
 * boot the app, so it is null there and omitted.
 * `environment` is the Laravel environment (`app.env`, #203), set by the
 * runner from the same posture, so it is null and omitted for the
 * standalone CLI too.
 * `comparison` records the context shown in human-readable reports.
 *
 * @internal
 */
final readonly class HealthReportData
{
    /** @internal */
    public const SCHEMA_VERSION = 1;

    /**
     * A short environment name such as `production` or `staging` (#203).
     * No dot, so a hostname or URL never passes.
     *
     * @internal
     */
    public const ENVIRONMENT_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';

    public int $schemaVersion;

    /**
     * @param  list<CheckResultData>  $checkResults
     * @param  list<UpgradeStepData>  $upgradeSteps
     * @param  list<array{taskId: string, task: string, expression: string, timezone: string, withoutOverlapping: bool, onOneServer: bool, runsInMaintenanceMode: bool, environments: list<string>, lateAfterMinutes: int}>|null  $schedule
     *
     * @internal
     */
    public function __construct(
        public array $checkResults,
        public array $upgradeSteps,
        public ?DateTimeImmutable $generatedAt = null,
        public ?string $excubiaVersion = null,
        public ?ProjectVersionsData $project = null,
        public ?string $release = null,
        public ?DateTimeImmutable $deployedAt = null,
        public ?string $javascriptLockfile = null,
        public ?array $schedule = null,
        public ?string $environment = null,
        public ?ReportComparisonData $comparison = null,
    ) {
        $this->schemaVersion = self::SCHEMA_VERSION;
    }

    /**
     * The environment name when it matches `ENVIRONMENT_PATTERN`, else null,
     * so an unexpected `app.env` is left out instead of sent.
     *
     * @internal
     */
    public static function environmentName(?string $environment): ?string
    {
        return $environment !== null && preg_match(self::ENVIRONMENT_PATTERN, $environment) === 1 ? $environment : null;
    }

    /**
     * The license inventory of `dependency-licenses`, or null when that
     * check did not run. Ignore rules drop findings, never inventory rows.
     *
     * @internal
     */
    public function licenses(): ?LicenseInventoryData
    {
        foreach ($this->checkResults as $checkResult) {
            if ($checkResult->licenseInventory !== null) {
                return $checkResult->licenseInventory;
            }
        }

        return null;
    }

    /**
     * The human summary from the spec. Counts fail and warn findings only.
     *
     * @internal
     */
    public function summaryLine(): string
    {
        $counts = [
            'critical' => 0,
            'high' => 0,
            'medium' => 0,
            'low' => 0,
        ];

        foreach ($this->findings() as $finding) {
            if ($finding->status !== FindingStatusEnum::Fail && $finding->status !== FindingStatusEnum::Warn) {
                continue;
            }

            $severity = $finding->severity->value;

            if (! isset($counts[$severity])) {
                continue;
            }

            $counts[$severity]++;
        }

        return $counts['critical'].' critical · '.$counts['high'].' high · '.$counts['medium'].' medium · '.$counts['low'].' low';
    }

    /**
     * Every finding, in check order. Pass rows are included.
     *
     * @return list<FindingData>
     *
     * @internal
     */
    public function findings(): array
    {
        $findings = [];

        foreach ($this->checkResults as $checkResult) {
            foreach ($checkResult->findings as $finding) {
                $findings[] = $finding;
            }
        }

        return $findings;
    }

    /**
     * Drop findings covered by an active ignore rule.
     *
     * Does not print the expired-rule warning. Call
     * `ExcubiaConfigurationData::expiredIgnoreWarnings` for that text.
     * Does not read the clock itself: `$today` is passed in so tests stay
     * deterministic.
     *
     * @internal
     */
    public function withoutIgnoredFindings(ExcubiaConfigurationData $configuration, DateTimeImmutable $today): self
    {
        $checkResults = [];

        foreach ($this->checkResults as $checkResult) {
            $remainingFindings = [];

            foreach ($checkResult->findings as $finding) {
                if ($configuration->isIgnored($finding, $today)) {
                    continue;
                }

                $remainingFindings[] = $finding;
            }

            $checkResults[] = CheckResultData::fromFindings(
                $checkResult->checkId,
                $checkResult->name,
                $remainingFindings,
                $checkResult->endOfLifeCycle,
                $checkResult->licenseInventory,
            );
        }

        return new self($checkResults, $this->upgradeSteps, $this->generatedAt, $this->excubiaVersion, $this->project, $this->release, $this->deployedAt, $this->javascriptLockfile, $this->schedule, $this->environment, $this->comparison);
    }

    /** @internal */
    public function withRelease(?string $release): self
    {
        return new self($this->checkResults, $this->upgradeSteps, $this->generatedAt, $this->excubiaVersion, $this->project, $release, $this->deployedAt, $this->javascriptLockfile, $this->schedule, $this->environment, $this->comparison);
    }

    /**
     * The report as a deploy marker: `excubia push --deploy` sends it with
     * the time of the deploy so the app can draw the marker.
     *
     * @internal
     */
    public function withDeployedAt(DateTimeImmutable $deployedAt): self
    {
        return new self($this->checkResults, $this->upgradeSteps, $this->generatedAt, $this->excubiaVersion, $this->project, $this->release, $deployedAt, $this->javascriptLockfile, $this->schedule, $this->environment, $this->comparison);
    }

    /**
     * Exit code from fail and warn findings at or above `$failOnSeverity`.
     *
     * Null means `--fail-on=none`: findings never return 1. Pass, skipped,
     * and info-only rows do not count. Upgrade steps do not count. Ignored
     * findings must already have been removed. With `$isStrict`, a check
     * skipped because a data source failed returns 3, unless a finding
     * already returns 1 (CI sees real findings first).
     *
     * @internal
     */
    public function exitCodeFor(?SeverityEnum $failOnSeverity, bool $isStrict = false): ExitCodeEnum
    {
        if ($failOnSeverity !== null && $this->hasFindingAtOrAbove($failOnSeverity)) {
            return ExitCodeEnum::FindingsAtOrAboveFailOn;
        }

        if ($isStrict && $this->dataSourceFailures() !== []) {
            return ExitCodeEnum::DataSourceFailure;
        }

        return ExitCodeEnum::NoFindingsAtOrAboveFailOn;
    }

    /** @internal */
    private function hasFindingAtOrAbove(SeverityEnum $failOnSeverity): bool
    {
        foreach ($this->findings() as $finding) {
            if ($finding->status !== FindingStatusEnum::Fail && $finding->status !== FindingStatusEnum::Warn) {
                continue;
            }

            if ($finding->severity->isAtLeastAsSevereAs($failOnSeverity)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Skipped rows whose data source failed. Deliberate skips (`--offline`,
     * a check that does not apply) are not included.
     *
     * @return list<FindingData>
     *
     * @internal
     */
    public function dataSourceFailures(): array
    {
        $failures = [];

        foreach ($this->findings() as $finding) {
            if ($finding->isDataSourceFailure()) {
                $failures[] = $finding;
            }
        }

        return $failures;
    }

    /**
     * The `--strict` error: one line per check that a data source failure
     * skipped, naming the source through the skip message.
     *
     * @internal
     */
    public function dataSourceFailureMessage(): string
    {
        $lines = ['--strict: checks were skipped because a data source failed:'];

        foreach ($this->dataSourceFailures() as $finding) {
            $lines[] = '  '.$finding->checkId.' ('.$finding->subject.'): '.$finding->message;
        }

        return implode("\n", $lines);
    }
}
