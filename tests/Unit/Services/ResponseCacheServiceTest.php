<?php

declare(strict_types=1);

use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Services\ResponseCacheService;

it('treats malformed cache entries as offline misses', function (string $contents) {
    $key = 'test-response';
    $entry = hash('sha256', $key).'.json';
    $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $contents = str_replace('<now>', $now->format(DATE_ATOM), $contents);
    $directory = temporaryProject([$entry => $contents]);
    $cache = new ResponseCacheService($directory, 24, true, false);

    expect(fn () => $cache->remember($key, fn () => throw new LogicException('An offline miss must never fetch.')))
        ->toThrow(DataSourceUnavailableException::class, 'No cached response is available for offline mode.')
        ->and(file_get_contents($directory.'/'.$entry))->toBe($contents);
})->with([
    'invalid JSON' => ['{'],
    'scalar JSON' => ['1'],
    'missing timestamp' => ['{"body":{"cached":true}}'],
    'invalid timestamp' => ['{"storedAt":"yesterday","body":{"cached":true}}'],
    'scalar body' => ['{"storedAt":"<now>","body":42}'],
]);

it('uses hours for expiration and preserves the exact timestamp on a cache hit', function (int $ageInSeconds, bool $isFresh) {
    // A long TTL distinguishes adjacent seconds-per-hour factors without a wall-clock race.
    $storedAt = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify("-{$ageInSeconds} seconds");
    $key = 'test-response';
    $entry = hash('sha256', $key).'.json';
    $directory = temporaryProject([
        $entry => json_encode([
            'storedAt' => $storedAt->format(DATE_ATOM),
            'body' => ['cached' => true],
        ], JSON_THROW_ON_ERROR),
    ]);
    $cache = new ResponseCacheService($directory, 10_000, false, false);
    $response = $cache->rememberWithTimestamp($key, fn () => ['cached' => false]);

    expect($response->body)->toBe(['cached' => $isFresh]);

    if ($isFresh) {
        expect($response->fetchedAt->format(DATE_ATOM))->toBe($storedAt->format(DATE_ATOM));
    } else {
        expect($response->fetchedAt->getTimestamp())->toBeGreaterThan($storedAt->getTimestamp())
            ->and($cache->remember($key, fn () => throw new LogicException('The refreshed entry should now be cached.')))
            ->toBe(['cached' => false]);
    }
})->with([
    'one second per hour below the boundary' => [35_995_000, true],
    'one second per hour above the boundary' => [36_005_000, false],
]);

it('skips unrelated entries and clears every cached response in the directory', function () {
    $firstEntry = str_repeat('a', 64).'.json';
    $secondEntry = str_repeat('b', 64).'.json';
    $directoryEntry = str_repeat('c', 64).'.json';
    $directory = temporaryProject([
        '00-settings.json' => '{}',
        $firstEntry => '{}',
        $secondEntry => '{}',
        $directoryEntry.'/retained.txt' => 'contents',
    ]);

    (new ResponseCacheService($directory, 24, false, false))->clear();

    expect(scandir($directory))->toBe(['.', '..', '00-settings.json', $directoryEntry])
        ->and(file_get_contents($directory.'/'.$directoryEntry.'/retained.txt'))->toBe('contents');
});

it('can clear a cache directory before any responses are stored', function () {
    $directory = temporaryProject([]).'/cache';

    (new ResponseCacheService($directory, 24, false, false))->clear();

    expect(file_exists($directory))->toBeFalse();
});

it('bypasses an existing cache and leaves the stored response untouched', function () {
    $key = 'test-response';
    $entry = hash('sha256', $key).'.json';
    $timestamp = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DATE_ATOM);
    $contents = json_encode(['storedAt' => $timestamp, 'body' => ['cached' => true]], JSON_THROW_ON_ERROR);
    $directory = temporaryProject([$entry => $contents]);
    $cache = new ResponseCacheService($directory, 24, false, true);

    expect($cache->remember($key, fn () => ['cached' => false]))->toBe(['cached' => false])
        ->and(file_get_contents($directory.'/'.$entry))->toBe($contents);
});
