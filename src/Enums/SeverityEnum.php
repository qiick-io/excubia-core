<?php

declare(strict_types=1);

namespace Qiick\Excubia\Enums;

/**
 * How serious a finding is. A higher weight outranks a lower one when
 * `--fail-on` decides the process exit code.
 *
 * @internal
 */
enum SeverityEnum: string
{
    /** @internal */
    case Critical = 'critical';
    /** @internal */
    case High = 'high';
    /** @internal */
    case Medium = 'medium';
    /** @internal */
    case Low = 'low';
    /** @internal */
    case Info = 'info';

    /**
     * True when this severity is the threshold or more serious than it.
     *
     * Critical outranks high, high outranks medium, medium outranks low,
     * and low outranks info.
     *
     * @internal
     */
    public function isAtLeastAsSevereAs(self $threshold): bool
    {
        return $this->weight() >= $threshold->weight();
    }

    /**
     * Comparable rank used by `isAtLeastAsSevereAs`. Not a user-facing score.
     *
     * @internal
     */
    public function weight(): int
    {
        return match ($this) {
            self::Critical => 5,
            self::High => 4,
            self::Medium => 3,
            self::Low => 2,
            self::Info => 1,
        };
    }
}
