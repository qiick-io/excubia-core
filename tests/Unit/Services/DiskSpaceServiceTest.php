<?php

declare(strict_types=1);

use Qiick\Excubia\Services\DiskSpaceService;
use Qiick\Excubia\Tests\Support\DiskSpaceMeasurements;

require_once dirname(__DIR__, 2).'/Support/DiskSpaceMeasurements.php';

it('measures the used share of the disk holding a directory', function () {
    $usedPercent = (new DiskSpaceService)->usedPercent(sys_get_temp_dir());

    expect($usedPercent)->toBeInt()
        ->and($usedPercent)->toBeGreaterThanOrEqual(0)
        ->and($usedPercent)->toBeLessThanOrEqual(100);
});

it('measures the used and total bytes of the disk holding a directory', function () {
    $usage = (new DiskSpaceService)->usage(sys_get_temp_dir());

    expect($usage)->toBeArray()
        ->and($usage['totalBytes'] ?? 0)->toBeGreaterThan(0)
        ->and($usage['usedBytes'] ?? -1)->toBeGreaterThanOrEqual(0)
        ->and($usage['usedBytes'] ?? 0)->toBeLessThanOrEqual($usage['totalBytes'] ?? 0)
        ->and((new DiskSpaceService)->usage(sys_get_temp_dir().'/excubia-missing-'.bin2hex(random_bytes(4))))->toBeNull();
});

it('gives null for a directory that does not exist', function () {
    expect((new DiskSpaceService)->usedPercent(sys_get_temp_dir().'/excubia-missing-'.bin2hex(random_bytes(4))))->toBeNull();
});

it('rounds disk usage down and retains the measured byte counts', function () {
    $directory = temporaryProject([]);
    DiskSpaceMeasurements::$byDirectory[$directory] = ['total' => 1000.0, 'free' => 334.0];

    try {
        $service = new DiskSpaceService;

        expect($service->usage($directory))->toBe(['usedBytes' => 666.0, 'totalBytes' => 1000.0])
            ->and($service->usedPercent($directory))->toBe(66);
    } finally {
        unset(DiskSpaceMeasurements::$byDirectory[$directory]);
        rmdir($directory);
    }
});

it('treats a failed measurement or a zero-sized disk as unavailable', function (float|false $total, float|false $free) {
    $directory = temporaryProject([]);
    DiskSpaceMeasurements::$byDirectory[$directory] = ['total' => $total, 'free' => $free];

    try {
        $service = new DiskSpaceService;

        expect($service->usage($directory))->toBeNull()
            ->and($service->usedPercent($directory))->toBeNull();
    } finally {
        unset(DiskSpaceMeasurements::$byDirectory[$directory]);
        rmdir($directory);
    }
})->with([
    'total unavailable' => [false, 0.0],
    'free unavailable' => [1.0, false],
    'empty disk' => [0.0, 0.0],
    'negative total' => [-1.0, 0.0],
]);
