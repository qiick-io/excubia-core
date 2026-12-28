<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

/**
 * Pairs the wire type of an aggregate with its key under runtime in excubia.json.
 *
 * @api
 */
final readonly class RuntimeTypeData
{
    public function __construct(public string $value, public string $configurationKey) {}
}
