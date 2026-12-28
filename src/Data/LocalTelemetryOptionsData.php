<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

/**
 * Shares the configuration and runtime selection between local collector registration and draining.
 *
 * @api
 */
final readonly class LocalTelemetryOptionsData
{
    /**
     * @param  list<string>  $enabledTypes  Wire type values. A type omitted from the list is off.
     * @param  array<string, float>  $sampleRates  Fallback rates by wire type. File rates take precedence.
     */
    public function __construct(
        public string $configPath,
        public array $enabledTypes,
        public array $sampleRates = [],
    ) {}
}
