<?php

declare(strict_types=1);

use Qiick\Excubia\Services\PhpRuntimeService;

it('reads OPcache consistently and the php.ini switches it is given, without an unsuppressed warning', function () {
    $previousDisplayErrors = ini_set('display_errors', '1');
    $previousLogErrors = ini_set('log_errors', '0');
    // Suppressed warnings are swallowed: opcache_get_status() warns on a host that restricts the OPcache API.
    // Any other warning fails the test.
    set_error_handler(static function (int $severity, string $message): bool {
        if ((error_reporting() & $severity) === 0) {
            return true;
        }

        throw new ErrorException($message, 0, $severity);
    });

    try {
        // An independent probe of this host: the service must report what OPcache itself says.
        $status = function_exists('opcache_get_status') ? @opcache_get_status(false) : false;
        $isOpcacheEnabled = is_array($status) && ($status['opcache_enabled'] ?? false) === true;
        $runtime = (new PhpRuntimeService)->read();
    } finally {
        restore_error_handler();
        ini_set('display_errors', (string) $previousDisplayErrors);
        ini_set('log_errors', (string) $previousLogErrors);
    }

    expect($runtime['isDisplayErrorsEnabled'])->toBeTrue()
        ->and($runtime['isLogErrorsEnabled'])->toBeFalse()
        ->and($runtime['isOpcacheEnabled'])->toBe($isOpcacheEnabled);

    if (! $isOpcacheEnabled) {
        expect($runtime['hitRate'])->toBeNull()
            ->and($runtime['memoryUsedPercent'])->toBeNull()
            ->and($runtime['cachedScripts'])->toBeNull();
    }
});

it('reads php.ini switches written with spaces and in any case', function (string|false $value, bool $isOn) {
    expect(PhpRuntimeService::isOn($value))->toBe($isOn);
})->with([
    'padded On' => [' On ', true],
    'stderr' => ['STDERR', true],
    'off' => ['Off', false],
    'missing' => [false, false],
]);

it('computes the OPcache hit rate to two decimals', function (array $statistics, ?float $hitRate) {
    expect(PhpRuntimeService::hitRate($statistics))->toBe($hitRate);
})->with([
    'a third' => [['hits' => 1, 'misses' => 2], 33.33],
    'half' => [['hits' => 5, 'misses' => 5], 50.0],
    'no hits counter' => [['misses' => 3], null],
    'nothing yet' => [['hits' => 0, 'misses' => 0], null],
]);

it('computes the used OPcache memory, wasted memory included, to two decimals', function (array $memory, ?float $usedPercent) {
    expect(PhpRuntimeService::memoryUsedPercent($memory))->toBe($usedPercent);
})->with([
    'a third' => [['used_memory' => 1, 'free_memory' => 2, 'wasted_memory' => 0], 33.33],
    'half' => [['used_memory' => 10, 'free_memory' => 10, 'wasted_memory' => 0], 50.0],
    'all used or wasted' => [['used_memory' => 5, 'free_memory' => 0, 'wasted_memory' => 5], 100.0],
    'no used counter' => [['free_memory' => 4, 'wasted_memory' => 4], null],
]);
