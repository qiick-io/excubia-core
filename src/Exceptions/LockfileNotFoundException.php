<?php

declare(strict_types=1);

namespace Qiick\Excubia\Exceptions;

use RuntimeException;

/**
 * `composer.lock` is required for every scan. Callers map this to exit code 2.
 *
 * @api catch-only
 */
final class LockfileNotFoundException extends RuntimeException
{
    /** @internal */
    public function __construct(string $projectRoot)
    {
        parent::__construct('composer.lock was not found in '.$projectRoot.'.', 2);
    }
}
