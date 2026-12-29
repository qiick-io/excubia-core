<?php

declare(strict_types=1);

namespace Qiick\Excubia\Enums;

/**
 * Values accepted by `--format`. `sarif` is SARIF 2.1.0 for GitHub code
 * scanning (D6).
 *
 * @internal
 */
enum ReportFormatEnum: string
{
    /** @internal */
    case Table = 'table';
    /** @internal */
    case Json = 'json';
    /** @internal */
    case Markdown = 'markdown';
    /** @internal */
    case Sarif = 'sarif';

    /**
     * Formats parsed by tools, whose stdout must carry the report alone (no banner, #197).
     *
     * @internal
     */
    public function isMachineReadable(): bool
    {
        return $this === self::Json || $this === self::Sarif;
    }
}
