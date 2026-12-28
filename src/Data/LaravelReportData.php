<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

/**
 * The existing report JSON payload, ready for a local consumer to store.
 *
 * @api
 */
final readonly class LaravelReportData
{
    /** @param  array<string, mixed>  $payload  See docs/report-schema.json. */
    public function __construct(public array $payload) {}
}
