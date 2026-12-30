<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Collects the inputs needed to compare two human-readable reports.
 *
 * @internal
 */
final readonly class ReportComparisonData
{
    /** @internal */
    public function __construct(
        public bool $shouldIncludeDevelopmentDependencies,
        public ?string $collectorRevision,
        public ?int $targetLaravelMajor,
        public ?DateTimeImmutable $oldestPackagistFetch,
    ) {}

    /** @internal */
    public function summaryLine(): string
    {
        $developmentScope = $this->shouldIncludeDevelopmentDependencies ? 'true' : 'false';
        $metadataTimestamp = $this->oldestPackagistFetch?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');

        return 'includeDev='.$developmentScope
            .' · Collector revision '.($this->collectorRevision ?? 'unknown')
            .' · Next Laravel major '.($this->targetLaravelMajor ?? 'unavailable')
            .' · Oldest Packagist fetch '.($metadataTimestamp ?? 'unavailable');
    }
}
