<?php

declare(strict_types=1);

namespace Qiick\Excubia\Checks;

use Qiick\Excubia\Contracts\HealthCheckContract;
use Qiick\Excubia\Data\CheckResultData;
use Qiick\Excubia\Data\ExcubiaConfigurationData;
use Qiick\Excubia\Data\FindingData;
use Qiick\Excubia\Data\PackagistVersionData;
use Qiick\Excubia\Data\ProjectSnapshotData;
use Qiick\Excubia\Enums\FindingStatusEnum;
use Qiick\Excubia\Enums\SeverityEnum;
use Qiick\Excubia\Enums\SkipReasonEnum;
use Qiick\Excubia\Services\PackagistApiService;

/**
 * Flags Packagist packages marked abandoned. A direct dependency fails
 * at high. A transitive dependency warns at medium.
 *
 * @internal
 */
final class ComposerAbandonedCheck implements HealthCheckContract
{
    /** @internal */
    public function __construct(private readonly PackagistApiService $packagistApi) {}

    /** @internal */
    public function id(): string
    {
        return 'composer-abandoned';
    }

    /** @internal */
    public function name(): string
    {
        return 'Abandoned packages';
    }

    /** @internal */
    public function run(ProjectSnapshotData $projectSnapshot, ExcubiaConfigurationData $configuration): CheckResultData
    {
        $findings = FindingData::privatePackagesSkipped($this->id(), $configuration->privatePackageNames($projectSnapshot->composerPackages), 'Packagist');

        foreach ($configuration->publicPackages($projectSnapshot->composerPackages) as $package) {
            $versions = $this->packagistApi->versionsIfAvailable($package->name);

            if ($versions === null) {
                return CheckResultData::skipped($this->id(), $this->name(), $package->name, 'Packagist metadata did not respond.', SkipReasonEnum::DataSourceFailure);
            }

            $abandoned = $this->abandonedFlag($versions);

            if ($abandoned === null || $abandoned === false) {
                continue;
            }

            $findings[] = new FindingData(
                checkId: $this->id(),
                severity: $package->isDirectDependency ? SeverityEnum::High : SeverityEnum::Medium,
                status: $package->isDirectDependency ? FindingStatusEnum::Fail : FindingStatusEnum::Warn,
                subject: $package->name,
                message: $package->isDirectDependency
                    ? 'Abandoned direct dependency.'
                    : 'Abandoned transitive dependency.',
                fixHint: is_string($abandoned)
                    ? 'Replace with '.$abandoned.'.'
                    : 'no replacement suggested',
                evidenceUrl: 'https://packagist.org/packages/'.$package->name,
                details: [
                    'package' => $package->name,
                    'lockedVersion' => $package->version,
                    'replacement' => is_string($abandoned) ? $abandoned : null,
                ],
            );
        }

        return CheckResultData::fromFindings($this->id(), $this->name(), $findings);
    }

    /**
     * First non-false abandoned flag across versions: replacement name, true, or null.
     *
     * @param  list<PackagistVersionData>  $versions
     *
     * @internal
     */
    private function abandonedFlag(array $versions): string|bool|null
    {
        foreach ($versions as $version) {
            if (is_string($version->abandoned) && $version->abandoned !== '') {
                return $version->abandoned;
            }

            if ($version->abandoned === true) {
                return true;
            }
        }

        return null;
    }
}
