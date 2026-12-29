<?php

declare(strict_types=1);

namespace Qiick\Excubia\Exceptions;

use RuntimeException;

/**
 * A public data source did not answer.
 *
 * API clients throw this. Checks must not let it escape `run`: the runner
 * turns it into a skipped result marked as a data-source failure, which
 * `--strict` turns into exit code 3. `push` uses
 * `httpStatus` to tell a rejected token from an unreachable app; it is
 * null when no HTTP response arrived.
 *
 * @internal
 */
final class DataSourceUnavailableException extends RuntimeException
{
    /** @internal */
    public function __construct(
        public readonly string $dataSourceName,
        string $message,
        ?\Throwable $previous = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
