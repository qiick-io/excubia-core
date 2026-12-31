<?php

declare(strict_types=1);

use Qiick\Excubia\Services\DiskSpaceService;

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

/**
 * A stream directory has metadata but no native filesystem block counts.
 */
final class DiskSpaceDirectoryStreamWrapper
{
    /** @var resource */
    public $context;

    /** @return array{mode: int} */
    public function url_stat(string $path, int $flags): array
    {
        return ['mode' => 0040755];
    }
}

it('returns no usage when a directory exists but has no native disk measurement', function () {
    $protocol = 'excubia-disk-fixture';
    $directory = $protocol.'://storage';
    expect(stream_wrapper_register($protocol, DiskSpaceDirectoryStreamWrapper::class))->toBeTrue();
    // Native disk functions warn for directories without a filesystem behind them.
    set_error_handler(static fn (int $severity, string $message): bool => str_starts_with($message, 'disk_total_space():') || str_starts_with($message, 'disk_free_space():'),
        E_WARNING,
    );

    try {
        expect(is_dir($directory))->toBeTrue()
            ->and((new DiskSpaceService)->usage($directory))->toBeNull()
            ->and((new DiskSpaceService)->usedPercent($directory))->toBeNull();
    } finally {
        restore_error_handler();
        stream_wrapper_unregister($protocol);
    }
});
