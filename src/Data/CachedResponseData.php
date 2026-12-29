<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

use DateTimeImmutable;

/**
 * A response body and its original fetch time, preserved across cache hits.
 *
 * @internal
 */
final readonly class CachedResponseData
{
    /**
     * @param  array<array-key, mixed>  $body
     *
     * @internal
     */
    public function __construct(
        public array $body,
        public DateTimeImmutable $fetchedAt,
    ) {}
}
