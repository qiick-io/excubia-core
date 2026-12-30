<?php

declare(strict_types=1);

use Qiick\Excubia\Exceptions\InvalidConfigurationException;
use Qiick\Excubia\Services\HealthResultStoreService;

it('writes the payload and reads it back', function () {
    $path = temporaryProject([]).'/excubia/health.json';
    $store = new HealthResultStoreService($path);
    $payload = '{"finishedAt":1700000000,"checkResults":[]}';

    expect($store->read())->toBeNull();

    $store->write($payload);

    expect($store->read())->toBe($payload)
        ->and(glob(dirname($path).'/*.tmp'))->toBe([]);
});

it('treats a file that is not an Oh Dear document as no result', function (string $contents) {
    $path = temporaryProject(['health.json' => $contents]).'/health.json';

    expect((new HealthResultStoreService($path))->read())->toBeNull();
})->with([
    'not json' => ['{'],
    'string finishedAt' => ['{"finishedAt":"1700000000","checkResults":[]}'],
    'no checkResults' => ['{"finishedAt":1700000000}'],
    'checkResults object' => ['{"finishedAt":1700000000,"checkResults":{"a":1}}'],
]);

/**
 * Maps `health-store-recording://` paths onto a real directory and records
 * every path a write creates, so a test can see the temporary file.
 */
final class HealthStoreRecordingStreamWrapper
{
    public static string $root = '';

    /** @var list<string> */
    public static array $openedPaths = [];

    /** @var list<array{string, string}> */
    public static array $renames = [];

    /** @var resource|null */
    public $context;

    /** @var resource|false */
    private $handle = false;

    private static function realPath(string $path): string
    {
        return self::$root.substr($path, strlen('health-store-recording://'));
    }

    public function stream_open(string $path, string $mode): bool
    {
        self::$openedPaths[] = $path;
        $this->handle = fopen(self::realPath($path), $mode);

        return $this->handle !== false;
    }

    public function stream_write(string $data): int
    {
        return $this->handle === false ? 0 : (int) fwrite($this->handle, $data);
    }

    public function stream_close(): void
    {
        if ($this->handle !== false) {
            fclose($this->handle);
        }
    }

    public function rename(string $from, string $to): bool
    {
        self::$renames[] = [$from, $to];

        return rename(self::realPath($from), self::realPath($to));
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return mkdir(self::realPath($path), $mode, ($options & STREAM_MKDIR_RECURSIVE) !== 0);
    }

    public function unlink(string $path): bool
    {
        return unlink(self::realPath($path));
    }

    /**
     * @return array<int|string, int>|false
     */
    public function url_stat(string $path, int $flags): array|false
    {
        $realPath = self::realPath($path);

        return file_exists($realPath) ? stat($realPath) : false;
    }
}

/**
 * Runs a filesystem call whose PHP warning is the expected failure signal.
 */
function withoutHealthStoreWarnings(callable $callback): mixed
{
    set_error_handler(static fn (): bool => true, E_WARNING);

    try {
        return $callback();
    } finally {
        restore_error_handler();
    }
}

it('replaces the result atomically from a temporary file in the same directory', function () {
    $target = 'health-store-recording:///excubia/health.json';
    HealthStoreRecordingStreamWrapper::$root = temporaryProject(['excubia/health.json' => '{"finishedAt":1600000000,"checkResults":[]}']);
    HealthStoreRecordingStreamWrapper::$openedPaths = [];
    HealthStoreRecordingStreamWrapper::$renames = [];
    stream_wrapper_register('health-store-recording', HealthStoreRecordingStreamWrapper::class);

    try {
        (new HealthResultStoreService($target))->write('{"finishedAt":1700000000,"checkResults":[]}');
    } finally {
        stream_wrapper_unregister('health-store-recording');
    }

    $temporaryPath = HealthStoreRecordingStreamWrapper::$openedPaths[0] ?? '';

    // The old result is never opened for writing: readers see the old or the new file, never a partial one.
    expect(HealthStoreRecordingStreamWrapper::$openedPaths)->toHaveCount(1)
        ->and($temporaryPath)->not->toBe($target)
        ->and(dirname($temporaryPath))->toBe(dirname($target))
        ->and(HealthStoreRecordingStreamWrapper::$renames)->toBe([[$temporaryPath, $target]])
        ->and(file_get_contents(HealthStoreRecordingStreamWrapper::$root.'/excubia/health.json'))->toBe('{"finishedAt":1700000000,"checkResults":[]}')
        ->and(glob(HealthStoreRecordingStreamWrapper::$root.'/excubia/*'))->toBe([HealthStoreRecordingStreamWrapper::$root.'/excubia/health.json']);
});

it('creates missing parent directories with group write access', function () {
    $root = temporaryProject([]);
    // With no umask the directory keeps the mode the service asks for, so losing group write shows.
    $previousUmask = umask(0);

    try {
        (new HealthResultStoreService($root.'/storage/excubia/health.json'))->write('{"finishedAt":1700000000,"checkResults":[]}');
    } finally {
        umask($previousUmask);
    }

    expect(fileperms($root.'/storage') & 0777)->toBe(0775)
        ->and(fileperms($root.'/storage/excubia') & 0777)->toBe(0775)
        ->and(is_file($root.'/storage/excubia/health.json'))->toBeTrue();
});

it('refuses a result directory that cannot be created', function () {
    $root = temporaryProject(['storage' => 'a file, not a directory']);

    expect(fn () => withoutHealthStoreWarnings(fn () => (new HealthResultStoreService($root.'/storage/excubia/health.json'))->write('{}')))
        ->toThrow(InvalidConfigurationException::class, 'The health result directory could not be created.');
});

it('removes the temporary file when the result cannot replace the old one', function () {
    $root = temporaryProject(['excubia/health.json/keep' => 'a directory where the result should go']);

    expect(fn () => withoutHealthStoreWarnings(fn () => (new HealthResultStoreService($root.'/excubia/health.json'))->write('{}')))
        ->toThrow(InvalidConfigurationException::class, 'The health result could not be stored.')
        ->and(glob($root.'/excubia/*.tmp'))->toBe([]);
});

it('treats an unreadable result file as no result', function () {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $this->markTestSkipped('root reads every file.');
    }

    $path = temporaryProject(['health.json' => '{"finishedAt":1700000000,"checkResults":[]}']).'/health.json';
    chmod($path, 0000);

    try {
        expect(withoutHealthStoreWarnings(fn () => (new HealthResultStoreService($path))->read()))->toBeNull();
    } finally {
        chmod($path, 0644);
    }
});
