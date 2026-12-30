<?php

declare(strict_types=1);

namespace Qiick\Excubia\Data;

/**
 * The two GitHub fields the stale-package check needs. Nothing else is kept.
 *
 * @internal
 */
final readonly class GitHubRepositoryData
{
    /** @internal */
    public function __construct(
        public string $fullName,
        public bool $isArchived,
        public ?string $pushedAt,
    ) {}
}
