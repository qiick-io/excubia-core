<?php

declare(strict_types=1);

namespace Qiick\Excubia\Services;

use Composer\InstalledVersions;
use DateTimeImmutable;
use Qiick\Excubia\Checks\ComposerAbandonedCheck;
use Qiick\Excubia\Checks\ComposerAdvisoriesCheck;
use Qiick\Excubia\Checks\ComposerOutdatedCheck;
use Qiick\Excubia\Checks\ComposerStaleCheck;
use Qiick\Excubia\Checks\DependencyLicensesCheck;
use Qiick\Excubia\Checks\EnvExampleSyncCheck;
use Qiick\Excubia\Checks\LaravelApiTokensCheck;
use Qiick\Excubia\Checks\LaravelAppKeyCheck;
use Qiick\Excubia\Checks\LaravelBackupsCheck;
use Qiick\Excubia\Checks\LaravelCacheCheck;
use Qiick\Excubia\Checks\LaravelCashierCheck;
use Qiick\Excubia\Checks\LaravelCorsWildcardCheck;
use Qiick\Excubia\Checks\LaravelDatabaseCheck;
use Qiick\Excubia\Checks\LaravelDatabaseConnectionsCheck;
use Qiick\Excubia\Checks\LaravelDatabaseSizeCheck;
use Qiick\Excubia\Checks\LaravelDebugModeCheck;
use Qiick\Excubia\Checks\LaravelDevPackagesCheck;
use Qiick\Excubia\Checks\LaravelDiskSpaceCheck;
use Qiick\Excubia\Checks\LaravelEndOfLifeCheck;
use Qiick\Excubia\Checks\LaravelFailedJobsCheck;
use Qiick\Excubia\Checks\LaravelLogLevelCheck;
use Qiick\Excubia\Checks\LaravelMaintenanceModeCheck;
use Qiick\Excubia\Checks\LaravelNextMajorBlockerCheck;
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
use Qiick\Excubia\Checks\NodeEndOfLifeCheck;
use Qiick\Excubia\Checks\NpmAdvisoriesCheck;
use Qiick\Excubia\Checks\NpmOutdatedCheck;
use Qiick\Excubia\Checks\PhpEndOfLifeCheck;
use Qiick\Excubia\Checks\PhpOpcacheCheck;
use Qiick\Excubia\Checks\PhpPlatformRequirementsCheck;
use Qiick\Excubia\Checks\PhpProductionIniCheck;
use Qiick\Excubia\Contracts\HealthCheckContract;
use Qiick\Excubia\Contracts\HttpClientContract;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\HealthReportData;
use Qiick\Excubia\Data\LaravelPostureData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Data\ProjectVersionsData;
use Qiick\Excubia\Data\ReportComparisonData;
use Qiick\Excubia\Enums\SkipReasonEnum;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Exceptions\LockfileNotFoundException;
use Qiick\Excubia\Registries\HealthCheckRegistry;

/**
 * Runs the spec's checks in order, applies ignore rules, and builds the report.
 *
 * A data-source outage becomes a skipped check marked
 * `SkipReasonEnum::DataSourceFailure` (or `Offline` under `--offline`);
 * the command decides whether `--strict` turns it into exit code 3. This
 * service does not write the report and does not print warnings.
 *
 * @internal
 */
final class HealthCheckRunnerService
{
    /** @internal */
    private const PACKAGE_NAME = 'qiick/excubia-core';

    /** @internal */
    public function __construct(
        private readonly HttpClientContract $httpClient,
        private readonly DateTimeImmutable $today,
        private readonly ProjectSnapshotService $projectSnapshot = new ProjectSnapshotService,
        private readonly UpgradePlanService $upgradePlan = new UpgradePlanService,
    ) {}

    /**
     * `$laravelPosture` is passed by the Artisan commands only; without it
     * the `laravel-*` posture checks are skipped ("requires Artisan"). With
     * it, `$projectRoot` is the running app's base path, so the snapshot
     * reports the running PHP version (#273).
     *
     * @param  list<string>|null  $onlyCheckIds
     * @param  list<string>|null  $skippedCheckIds
     * @return array{report: HealthReportData, expiredIgnoreWarnings: list<string>}
     *
     * @throws InvalidConfigurationException
     * @throws LockfileNotFoundException
     *
     * @internal
     */
    public function run(
        string $projectRoot,
        ExcubiaConfigurationData $configuration,
        ?array $onlyCheckIds,
        ?array $skippedCheckIds,
        bool $isOffline,
        bool $isCacheBypassed,
        ?LaravelPostureData $laravelPosture = null,
    ): array {
        return $this->runForSnapshot(
            $this->projectSnapshot->snapshot($projectRoot, $configuration, $laravelPosture !== null)->withLaravelPosture($laravelPosture),
            $configuration,
            $onlyCheckIds,
            $skippedCheckIds,
            $isOffline,
            $isCacheBypassed,
        );
    }

    /**
     * Runs the checks on values that were not read from a project directory.
     *
     * The web scanner receives package names and versions only, so it builds
     * the snapshot itself and never writes a lockfile to disk.
     *
     * @param  list<string>|null  $onlyCheckIds
     * @param  list<string>|null  $skippedCheckIds
     * @return array{report: HealthReportData, expiredIgnoreWarnings: list<string>}
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public function runForSnapshot(
        ProjectSnapshotData $snapshot,
        ExcubiaConfigurationData $configuration,
        ?array $onlyCheckIds,
        ?array $skippedCheckIds,
        bool $isOffline,
        bool $isCacheBypassed,
    ): array {
        $cache = new ResponseCacheService(
            $configuration->cacheDirectory,
            $configuration->cacheTtlHours,
            $isOffline,
            $isCacheBypassed,
        );
        $packagist = new PackagistApiService($this->httpClient, $cache);
        $registry = new HealthCheckRegistry($this->healthChecks($cache, $packagist));
        $checkResults = [];

        foreach ($registry->healthChecksFor($onlyCheckIds, $skippedCheckIds) as $healthCheck) {
            try {
                $checkResult = $healthCheck->run($snapshot, $configuration);
            } catch (DataSourceUnavailableException $exception) {
                $checkResult = CheckResultData::skipped(
                    $healthCheck->id(),
                    $healthCheck->name(),
                    $healthCheck->id(),
                    $exception->getMessage(),
                    SkipReasonEnum::DataSourceFailure,
                );
            }

            $checkResults[] = $isOffline ? $this->withOfflineSkips($checkResult) : $checkResult;
        }

        $raw = new HealthReportData($checkResults, [], $this->today, self::excubiaVersion(), ProjectVersionsData::fromSnapshot($snapshot, $checkResults), javascriptLockfile: $snapshot->javascriptLockfileName(), schedule: $snapshot->laravelPosture?->scheduledTasks, environment: HealthReportData::environmentName($snapshot->laravelPosture?->environment));
        $report = $raw->withoutIgnoredFindings($configuration, $this->today);

        return [
            'report' => new HealthReportData(
                $report->checkResults,
                $this->upgradePlan->plan($snapshot, $report->findings()),
                $report->generatedAt,
                $report->excubiaVersion,
                $report->project,
                javascriptLockfile: $report->javascriptLockfile,
                schedule: $report->schedule,
                environment: $report->environment,
                comparison: new ReportComparisonData(
                    shouldIncludeDevelopmentDependencies: $configuration->isDevelopmentDependencyIncluded,
                    collectorRevision: self::collectorRevision(),
                    targetLaravelMajor: $snapshot->nextLaravelMajor(),
                    oldestPackagistFetch: $packagist->oldestMetadataFetchedAt(),
                ),
            ),
            'expiredIgnoreWarnings' => $configuration->expiredIgnoreWarnings($raw->findings(), $this->today),
        ];
    }

    /**
     * Runs one check on a snapshot and drops its ignored findings, for the
     * `health` runtime type (#188). The response cache is offline, so even
     * a check that reads a data source could not send a request; the
     * `health` type only allows checks that never do.
     *
     * @throws InvalidConfigurationException for an unknown check id
     *
     * @internal
     */
    public function runCheck(ProjectSnapshotData $snapshot, ExcubiaConfigurationData $configuration, string $checkId): CheckResultData
    {
        $cache = new ResponseCacheService(null, $configuration->cacheTtlHours, true, false);
        $packagist = new PackagistApiService($this->httpClient, $cache);
        $healthCheck = (new HealthCheckRegistry($this->healthChecks($cache, $packagist)))->healthChecksFor([$checkId], null)[0];
        $report = (new HealthReportData([$healthCheck->run($snapshot, $configuration)], []))->withoutIgnoredFindings($configuration, $this->today);

        return $report->checkResults[0];
    }

    /**
     * The installed package version, the same value `bin/excubia --version`
     * prints; `dev` when Composer does not know it.
     *
     * @internal
     */
    public static function excubiaVersion(): string
    {
        return self::hasInstalledPackage() ? (InstalledVersions::getPrettyVersion(self::PACKAGE_NAME) ?? 'dev') : 'dev';
    }

    /**
     * A source checkout can move ahead of Composer's installed reference.
     * Read the collector's own checkout, regardless of the project being scanned.
     *
     * @internal
     */
    private static function collectorRevision(): ?string
    {
        return (new ReleaseService)->gitCommit(dirname(__DIR__, 2))
            ?? (self::hasInstalledPackage() ? InstalledVersions::getReference(self::PACKAGE_NAME) : null);
    }

    /** @internal */
    private static function hasInstalledPackage(): bool
    {
        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled(self::PACKAGE_NAME);
    }

    /**
     * Under `--offline` no request is sent, so a data source that "did not
     * respond" is a cache miss the user asked for: a deliberate skip that
     * `--strict` must not turn into exit code 3.
     *
     * @internal
     */
    private function withOfflineSkips(CheckResultData $checkResult): CheckResultData
    {
        $findings = [];

        foreach ($checkResult->findings as $finding) {
            if (! $finding->isDataSourceFailure()) {
                $findings[] = $finding;

                continue;
            }

            $findings[] = new FindingData(
                checkId: $finding->checkId,
                severity: $finding->severity,
                status: $finding->status,
                subject: $finding->subject,
                message: $finding->message,
                fixHint: $finding->fixHint,
                evidenceUrl: $finding->evidenceUrl,
                advisoryId: $finding->advisoryId,
                skipReason: SkipReasonEnum::Offline,
                details: $finding->details,
            );
        }

        return CheckResultData::fromFindings($checkResult->checkId, $checkResult->name, $findings, $checkResult->endOfLifeCycle, $checkResult->licenseInventory);
    }

    /**
     * @return list<HealthCheckContract>
     *
     * @internal
     */
    private function healthChecks(ResponseCacheService $cache, PackagistApiService $packagist): array
    {
        $endOfLife = new EndOfLifeApiService($this->httpClient, $cache);
        $constraints = new ComposerConstraintService;

        return [
            new PhpEndOfLifeCheck($endOfLife, $this->today),
            new LaravelEndOfLifeCheck($endOfLife, $this->today),
            new NodeEndOfLifeCheck($endOfLife, $this->today),
            new ComposerAdvisoriesCheck($packagist, $constraints),
            new NpmAdvisoriesCheck(new OsvApiService($this->httpClient, $cache)),
            new ComposerAbandonedCheck($packagist),
            new ComposerStaleCheck($packagist, new GitHubRepositoryApiService($this->httpClient, $cache), $this->today),
            new LaravelNextMajorBlockerCheck($packagist, $constraints),
            new LaravelDebugModeCheck,
            new LaravelProductionCachesCheck,
            new LaravelPendingMigrationsCheck,
            new LaravelFailedJobsCheck,
            new LaravelSchedulerHeartbeatCheck,
            new LaravelMaintenanceModeCheck,
            new LaravelAppKeyCheck,
            new LaravelSessionSecurityCheck,
            new LaravelCorsWildcardCheck,
            new LaravelProductionDriversCheck,
            new LaravelLogLevelCheck,
            new LaravelDevPackagesCheck,
            new DependencyLicensesCheck(new SpdxExpressionService),
            new LaravelDatabaseCheck,
            new LaravelCacheCheck,
            new LaravelStorageCheck,
            new LaravelDiskSpaceCheck,
            new LaravelQueueBacklogCheck,
            new PhpPlatformRequirementsCheck($constraints),
            new EnvExampleSyncCheck,
            new ComposerOutdatedCheck($packagist, $constraints),
            new LaravelQueueWorkersCheck,
            new NpmOutdatedCheck(new NpmRegistryService($this->httpClient, $cache), $constraints),
            new LaravelBackupsCheck,
            new LaravelDatabaseConnectionsCheck,
            new LaravelDatabaseSizeCheck,
            new LaravelRedisMemoryCheck,
            new PhpOpcacheCheck,
            new PhpProductionIniCheck,
            new LaravelOctaneConfigCheck,
            new LaravelReverbCheck,
            new LaravelCashierCheck,
            new LaravelApiTokensCheck,
        ];
    }
}
