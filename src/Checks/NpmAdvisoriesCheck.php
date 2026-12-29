<?php

declare(strict_types=1);

namespace Qiick\Excubia\Checks;

use Qiick\Excubia\Contracts\HealthCheckContract;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Enums\SkipReasonEnum;
use Qiick\Excubia\Services\OsvApiService;

/**
 * Fails when OSV reports a vulnerability for a locked npm version.
 * Severity comes from a numeric CVSS score when one is present, otherwise medium.
 * The packages come from `package-lock.json`, `yarn.lock` or
 * `pnpm-lock.yaml` (#21); each finding names the lockfile in its message
 * and in `details.lockfile`.
 *
 * @internal
 */
final class NpmAdvisoriesCheck implements HealthCheckContract
{
    /** @internal */
    public function __construct(private readonly OsvApiService $osvApi) {}

    /** @internal */
    public function id(): string
    {
        return 'npm-advisories';
    }

    /** @internal */
    public function name(): string
    {
        return 'Known vulnerabilities (npm)';
    }

    /** @internal */
    public function run(ProjectSnapshotData $projectSnapshot, ExcubiaConfigurationData $configuration): CheckResultData
    {
        $lockfile = $projectSnapshot->javascriptLockfileName();

        if ($lockfile === null) {
            return CheckResultData::skipped($this->id(), $this->name(), 'npm', 'No JavaScript lockfile is present (pnpm-lock.yaml, yarn.lock or package-lock.json).');
        }

        $packages = [];

        foreach ($configuration->publicPackages($projectSnapshot->npmPackages) as $package) {
            $packages[] = ['name' => $package->name, 'version' => $package->version];
        }

        $vulnerabilities = $this->osvApi->vulnerabilitiesIfAvailable($packages);

        if ($vulnerabilities === null) {
            return CheckResultData::skipped($this->id(), $this->name(), 'npm', 'OSV.dev did not respond.', SkipReasonEnum::DataSourceFailure);
        }

        $findings = FindingData::privatePackagesSkipped($this->id(), $configuration->privatePackageNames($projectSnapshot->npmPackages), 'OSV.dev');

        foreach ($vulnerabilities as $vulnerability) {
            $findings[] = new FindingData(
                checkId: $this->id(),
                severity: $this->severity($vulnerability->severity),
                status: FindingStatusEnum::Fail,
                subject: $vulnerability->packageName,
                message: 'Known vulnerability '.$vulnerability->id.' (locked in '.$lockfile.').',
                fixHint: 'Update '.$vulnerability->packageName.' to ≥ fixed version.',
                evidenceUrl: 'https://osv.dev/vulnerability/'.$vulnerability->id,
                advisoryId: $vulnerability->id,
                // ponytail: the OSV batch answer carries ids only, so fixedVersions stays empty;
                // fetching each vulnerability (GET /v1/vulns/{id}) would fill it at one request per id.
                details: [
                    'package' => $vulnerability->packageName,
                    'lockedVersion' => $vulnerability->version,
                    'fixedVersions' => [],
                    'lockfile' => $lockfile,
                ],
            );
        }

        return CheckResultData::fromFindings($this->id(), $this->name(), $findings);
    }

    /**
     * Map a numeric CVSS score string onto SeverityEnum; non-numeric → medium.
     *
     * @internal
     */
    private function severity(?string $value): SeverityEnum
    {
        if ($value === null || preg_match('/^(\d+(?:\.\d+)?)$/', $value, $matches) !== 1) {
            return SeverityEnum::Medium;
        }

        $score = (float) $matches[1];

        if ($score >= 9.0) {
            return SeverityEnum::Critical;
        }

        if ($score >= 7.0) {
            return SeverityEnum::High;
        }

        if ($score >= 4.0) {
            return SeverityEnum::Medium;
        }

        return SeverityEnum::Low;
    }
}
