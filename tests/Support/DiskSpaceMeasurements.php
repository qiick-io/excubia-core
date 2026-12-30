<?php

declare(strict_types=1);

namespace Qiick\Excubia\Tests\Support {
    /**
     * Supplies filesystem measurements for individual test directories so
     * boundary tests do not depend on disk usage on the worker.
     */
    final class DiskSpaceMeasurements
    {
        /** @var array<string, array{total: float|false, free: float|false}> */
        public static array $byDirectory = [];
    }
}

namespace Qiick\Excubia\Services {
    use Qiick\Excubia\Tests\Support\DiskSpaceMeasurements;

    function disk_total_space(string $directory): float|false
    {
        return DiskSpaceMeasurements::$byDirectory[$directory]['total'] ?? \disk_total_space($directory);
    }

    function disk_free_space(string $directory): float|false
    {
        return DiskSpaceMeasurements::$byDirectory[$directory]['free'] ?? \disk_free_space($directory);
    }
}
