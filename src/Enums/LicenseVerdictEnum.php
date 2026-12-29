<?php

declare(strict_types=1);

namespace Qiick\Excubia\Enums;

/**
 * What `dependency-licenses` makes of a license id or expression.
 *
 * Ordered from harmless to worst: `OR` keeps the best option, `AND` the
 * worst (`SpdxExpressionService`). Internal, not part of the report.
 *
 * @internal
 */
enum LicenseVerdictEnum: int
{
    /** @internal */
    case Permitted = 0;
    /** @internal */
    case Unknown = 1;
    /** @internal */
    case StrongCopyleft = 2;
    /** @internal */
    case Denied = 3;
}
