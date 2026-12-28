<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

/**
 * Counts batches newly stored by the callbacks in one local drain.
 *
 * @api
 */
final readonly class LocalTelemetryDrainData
{
    public function __construct(public int $runtime, public int $exceptions) {}
}
