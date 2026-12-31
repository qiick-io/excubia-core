<?php

declare(strict_types=1);

namespace Qiick\Excubia\Services;

use DateTimeImmutable;
use DateTimeZone;
use Qiick\Excubia\Data\CachedResponseData;
use Qiick\Excubia\Exceptions\DataSourceUnavailableException;
use Qiick\Excubia\Exceptions\InvalidConfigurationException;

/**
 * File cache for data-source bodies.
 *
 * A null directory uses a per-user directory in the operating-system
 * temporary directory so the scanned project is not written. That shared
 * location is trusted only when it is a real directory owned by the current
 * user and not writable by others; otherwise the cache is skipped, so another
 * local user cannot plant responses (hiding advisories) or point it at their
 * choice of directory with a symlink. A cache file that is a symlink or is
 * listed in the scanned repository's git index is neither read nor written;
 * the index is read directly, without running git, and a layout this reader
 * does not follow (split or sparse) counts as listing the file. The cache key is a hash of the request identity. Headers,
 * including a GitHub token, are not part of the key and are not written.
 * Only files named like a cache key are ever deleted.
 *
 * @internal
 */
final class ResponseCacheService
{
    /**
     * @param  string|null  $temporaryDirectory  tests point the shared temporary directory elsewhere; null is sys_get_temp_dir()
     *
     * @internal
     */
    public function __construct(
        private readonly ?string $directory,
        private readonly int $ttlHours,
        private readonly bool $isOffline = false,
        private readonly bool $isBypassed = false,
        private readonly ?string $temporaryDirectory = null,
    ) {}

    /**
     * @param  callable(): array<int|string, mixed>  $resolve
     * @return array<int|string, mixed>
     *
     * @throws DataSourceUnavailableException
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public function remember(string $cacheKey, callable $resolve): array
    {
        return $this->rememberWithTimestamp($cacheKey, $resolve)->body;
    }

    /**
     * Retain the fetch time when reading an existing cache entry.
     *
     * @param  callable(): array<int|string, mixed>  $resolve
     *
     * @throws DataSourceUnavailableException
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public function rememberWithTimestamp(string $cacheKey, callable $resolve): CachedResponseData
    {
        $isUsable = ! $this->isBypassed && $this->isTrustedDirectory();

        if ($isUsable) {
            $cached = $this->read($cacheKey);

            if ($cached !== null) {
                return $cached;
            }
        }

        if ($this->isOffline) {
            throw new DataSourceUnavailableException($cacheKey, 'No cached response is available for offline mode.');
        }

        $response = new CachedResponseData($resolve(), new DateTimeImmutable('now', new DateTimeZone('UTC')));

        if ($isUsable) {
            $this->write($cacheKey, $response);
        }

        return $response;
    }

    /**
     * Delete cached response files. A missing directory is already clear.
     *
     * Only the cache directory is touched. The scanned project is not: a
     * file the git index lists stays, even with a cache-shaped name.
     *
     * @throws InvalidConfigurationException
     *
     * @internal
     */
    public function clear(): void
    {
        $directory = $this->directory();

        if (! is_dir($directory) || ! $this->isTrustedDirectory()) {
            return;
        }

        $files = glob($directory.DIRECTORY_SEPARATOR.'*.json');

        if ($files === false) {
            throw new InvalidConfigurationException('The response cache could not be listed.');
        }

        foreach ($files as $file) {
            // A tracked file with a cache-shaped name belongs to the checkout, not to the cache.
            if (! is_file($file) || preg_match('/^[0-9a-f]{64}\.json$/', basename($file)) !== 1 || $this->isRepositoryProvided($file)) {
                continue;
            }

            if (! unlink($file)) {
                throw new InvalidConfigurationException('The response cache could not be cleared.');
            }
        }
    }

    /** @internal */
    private function read(string $cacheKey): ?CachedResponseData
    {
        $path = $this->path($cacheKey);

        if (! $this->isSafeEntry($path) || ! is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if ($contents === false) {
            return null;
        }

        try {
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! is_string($decoded['storedAt'] ?? null) || ! is_array($decoded['body'] ?? null)) {
            return null;
        }

        $storedAt = DateTimeImmutable::createFromFormat(DateTimeImmutable::ATOM, $decoded['storedAt'], new DateTimeZone('UTC'));

        if ($storedAt === false) {
            return null;
        }

        $ageInSeconds = (new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp() - $storedAt->getTimestamp();

        // A future storedAt would otherwise never expire and could hide a later advisory.
        if ($ageInSeconds < 0 || $ageInSeconds > $this->ttlHours * 3600) {
            return null;
        }

        return new CachedResponseData($decoded['body'], $storedAt);
    }

    /** @internal */
    private function write(string $cacheKey, CachedResponseData $response): void
    {
        $directory = $this->directory();

        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new InvalidConfigurationException('The response cache directory ['.$directory.'] could not be created.');
        }

        // Checked again after mkdir: another user may have created it in between.
        if (! $this->isTrustedDirectory()) {
            return;
        }

        $path = $this->path($cacheKey);

        if (! $this->isSafeEntry($path)) {
            return;
        }

        $payload = json_encode([
            'storedAt' => $response->fetchedAt->format(DateTimeImmutable::ATOM),
            'body' => $response->body,
        ], JSON_THROW_ON_ERROR);

        // Written beside the entry and renamed over it: a symlink planted at the path is replaced, never followed.
        $temporaryPath = $path.'.'.bin2hex(random_bytes(6)).'.tmp';

        if (file_put_contents($temporaryPath, $payload) === false || ! rename($temporaryPath, $path)) {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }

            throw new InvalidConfigurationException('The response cache could not be written.');
        }
    }

    /**
     * An entry path may be read or written only when it is absent or a
     * regular file that the scanned repository does not track: a symlink
     * there could point at a planted response or at a file to overwrite,
     * and a tracked file is part of the checkout, not of the cache.
     *
     * @internal
     */
    private function isSafeEntry(string $path): bool
    {
        clearstatcache(true, $path);

        if (is_link($path)) {
            return false;
        }

        if (file_exists($path) && ! is_file($path)) {
            return false;
        }

        return ! $this->isRepositoryProvided($path);
    }

    /** @internal */
    private function path(string $cacheKey): string
    {
        return $this->directory().DIRECTORY_SEPARATOR.hash('sha256', $cacheKey).'.json';
    }

    /** @internal */
    private function directory(): string
    {
        if ($this->isConfiguredDirectory()) {
            return (string) $this->directory;
        }

        $user = function_exists('posix_geteuid') ? (string) posix_geteuid() : get_current_user();

        return ($this->temporaryDirectory ?? sys_get_temp_dir()).DIRECTORY_SEPARATOR.'qiick-excubia-'.(preg_replace('/[^A-Za-z0-9_.-]/', '_', $user) ?? 'user');
    }

    /** @internal */
    private function isConfiguredDirectory(): bool
    {
        return $this->directory !== null && $this->directory !== '';
    }

    /**
     * A configured directory is the user's choice. The default one, in the
     * shared temporary directory, must not exist yet or be a real directory
     * owned by this user that nobody else can write to.
     *
     * @internal
     */
    private function isTrustedDirectory(): bool
    {
        if ($this->isConfiguredDirectory()) {
            $directory = $this->directory();
            clearstatcache(true, $directory);

            return ! is_link($directory);
        }

        $directory = $this->directory();
        clearstatcache(true, $directory);

        if (is_link($directory)) {
            return false;
        }

        if (! file_exists($directory)) {
            return true;
        }

        $permissions = fileperms($directory);
        $isOwned = ! function_exists('posix_geteuid') || fileowner($directory) === posix_geteuid();

        return is_dir($directory) && $isOwned && $permissions !== false && ($permissions & 0o022) === 0;
    }

    /**
     * A cache file committed with the scanned repository can hide advisories.
     * Untracked files, including a CI restore, stay usable.
     *
     * @internal
     */
    private function isRepositoryProvided(string $path): bool
    {
        // Only the directory is resolved: the index lists the entry path itself, and a symlinked entry is already refused.
        $resolvedDirectory = realpath(dirname($path));
        $resolved = ($resolvedDirectory === false ? dirname($path) : $resolvedDirectory).DIRECTORY_SEPARATOR.basename($path);
        $cursor = dirname($resolved);

        while ($cursor !== '/' && $cursor !== '.') {
            $gitDirectory = $this->gitDirectory($cursor);

            if ($gitDirectory !== null) {
                $relative = ltrim(substr(str_replace('\\', '/', $resolved), strlen(rtrim(str_replace('\\', '/', $cursor), '/'))), '/');

                return $this->indexContains($gitDirectory, $relative);
            }

            $parent = dirname($cursor);

            if ($parent === $cursor) {
                break;
            }

            $cursor = $parent;
        }

        return false;
    }

    /** @internal */
    private function gitDirectory(string $projectRoot): ?string
    {
        $gitPath = $projectRoot.DIRECTORY_SEPARATOR.'.git';

        if (is_dir($gitPath)) {
            return $gitPath;
        }

        if (! is_file($gitPath)) {
            return null;
        }

        $contents = file_get_contents($gitPath);

        if (! is_string($contents) || preg_match('/^gitdir:\s*(.+)$/m', $contents, $matches) !== 1) {
            return null;
        }

        $gitDirectory = trim($matches[1]);

        if ($gitDirectory === '') {
            return null;
        }

        if (! str_starts_with($gitDirectory, '/') && preg_match('#^[A-Za-z]:[\\\\/]#', $gitDirectory) !== 1) {
            $gitDirectory = $projectRoot.DIRECTORY_SEPARATOR.$gitDirectory;
        }

        return is_dir($gitDirectory) ? $gitDirectory : null;
    }

    /**
     * True when the git index lists `$relativePath`. A missing index lists
     * nothing, so an untracked restore still works. An unreadable or unknown
     * index is treated as listing the file, so a cache cannot be trusted.
     *
     * @internal
     */
    private function indexContains(string $gitDirectory, string $relativePath): bool
    {
        $indexPath = $gitDirectory.DIRECTORY_SEPARATOR.'index';

        if (! is_file($indexPath)) {
            return false;
        }

        $contents = file_get_contents($indexPath);

        if (! is_string($contents) || strlen($contents) < 12 || substr($contents, 0, 4) !== 'DIRC') {
            return true;
        }

        $unpackedVersion = unpack('N', substr($contents, 4, 4));
        $unpackedCount = unpack('N', substr($contents, 8, 4));
        $versionValue = is_array($unpackedVersion) ? $unpackedVersion[1] : 0;
        $countValue = is_array($unpackedCount) ? $unpackedCount[1] : 0;
        $version = is_int($versionValue) ? $versionValue : 0;
        $count = is_int($countValue) ? $countValue : 0;

        if ($version !== 2 && $version !== 3 && $version !== 4) {
            return true;
        }

        $offset = 12;
        $length = strlen($contents);
        $relativePath = self::foldIndexName($relativePath);
        $previousName = '';
        // Each entry is 40 bytes of stat data, the object id, then 2 bytes of flags.
        $hashLength = $this->objectIdLength($gitDirectory);
        $flagsOffset = 40 + $hashLength;

        for ($entry = 0; $entry < $count; $entry++) {
            $entryStart = $offset;

            if ($offset + $flagsOffset + 2 > $length) {
                return true;
            }

            $unpackedFlags = unpack('n', substr($contents, $offset + $flagsOffset, 2));
            $flagsValue = is_array($unpackedFlags) ? $unpackedFlags[1] : 0;
            $flags = is_int($flagsValue) ? $flagsValue : 0;
            $nameLength = $flags & 0x0FFF;
            $nameStart = $offset + $flagsOffset + 2;

            if (($flags & 0x4000) !== 0) {
                $nameStart += 2;
            }

            if ($version === 4) {
                $stripLength = $this->gitIndexVarint($contents, $nameStart);

                if ($stripLength === null || $stripLength > strlen($previousName)) {
                    return true;
                }

                $suffixEnd = strpos($contents, "\0", $nameStart);

                if ($suffixEnd === false) {
                    return true;
                }

                $name = substr($previousName, 0, strlen($previousName) - $stripLength).substr($contents, $nameStart, $suffixEnd - $nameStart);
                $nameEnd = $suffixEnd;
                $offset = $nameEnd + 1;
            } elseif ($nameLength === 0x0FFF) {
                $nameEnd = strpos($contents, "\0", $nameStart);

                if ($nameEnd === false) {
                    return true;
                }

                $name = substr($contents, $nameStart, $nameEnd - $nameStart);
                $offset = $nameEnd + 1;
                $offset += (8 - (($offset - $entryStart) % 8)) % 8;
            } else {
                $name = substr($contents, $nameStart, $nameLength);
                $nameEnd = $nameStart + $nameLength;
                $offset = $nameEnd + 1;
                $offset += (8 - (($offset - $entryStart) % 8)) % 8;
            }

            if (self::foldIndexName($name) === $relativePath) {
                return true;
            }

            $previousName = $name;
        }

        return $this->hasUnsupportedIndexExtension($contents, $offset, $hashLength);
    }

    /**
     * Comparable form of an index path. Case-insensitive and
     * normalisation-insensitive file systems (APFS, NTFS) open `Cache/x.json`
     * for `cache/x.json`, so names are compared case-folded and in NFC: a
     * near match counts as tracked, which fails closed.
     *
     * @internal
     */
    private static function foldIndexName(string $name): string
    {
        $name = str_replace('\\', '/', $name);

        if (class_exists(\Normalizer::class)) {
            $normalised = \Normalizer::normalize($name, \Normalizer::FORM_C);
            $name = is_string($normalised) ? $normalised : $name;
        }

        return mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
    }

    /**
     * True when the index keeps entries outside this file, which this reader
     * does not follow: a split index (`link`, the rest is in a shared index)
     * or a sparse index (`sdir`, one entry stands for a whole directory). A
     * malformed extension list counts as unsupported too.
     *
     * @internal
     */
    private function hasUnsupportedIndexExtension(string $contents, int $offset, int $hashLength): bool
    {
        $extensionsEnd = strlen($contents) - $hashLength;

        while ($offset < $extensionsEnd) {
            if ($offset + 8 > $extensionsEnd) {
                return true;
            }

            $signature = substr($contents, $offset, 4);
            $unpackedSize = unpack('N', substr($contents, $offset + 4, 4));
            $sizeValue = is_array($unpackedSize) ? $unpackedSize[1] : null;

            if ($signature === 'link' || $signature === 'sdir' || ! is_int($sizeValue)) {
                return true;
            }

            $offset += 8 + $sizeValue;
        }

        return $offset !== $extensionsEnd;
    }

    /**
     * 32 bytes in a SHA-256 repository (`extensions.objectFormat`), else 20.
     * A linked worktree reads the configuration of its common directory.
     *
     * @internal
     */
    private function objectIdLength(string $gitDirectory): int
    {
        $commonDirectoryFile = $gitDirectory.DIRECTORY_SEPARATOR.'commondir';
        $configDirectory = $gitDirectory;

        if (is_file($commonDirectoryFile)) {
            $commonDirectory = trim((string) file_get_contents($commonDirectoryFile));
            $isAbsolute = str_starts_with($commonDirectory, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $commonDirectory) === 1;
            $configDirectory = $isAbsolute ? $commonDirectory : $gitDirectory.DIRECTORY_SEPARATOR.$commonDirectory;
        }

        $configPath = $configDirectory.DIRECTORY_SEPARATOR.'config';
        $config = is_file($configPath) ? (string) file_get_contents($configPath) : '';

        return preg_match('/^\s*objectformat\s*=\s*sha256\s*$/mi', $config) === 1 ? 32 : 20;
    }

    /**
     * Git's index varint, used by version 4 path compression. Null when the
     * encoding is truncated.
     *
     * @internal
     */
    private function gitIndexVarint(string $contents, int &$offset): ?int
    {
        $length = strlen($contents);

        if ($offset >= $length) {
            return null;
        }

        $byte = ord($contents[$offset]);
        $offset++;
        $value = $byte & 0x7F;

        while (($byte & 0x80) !== 0) {
            if ($offset >= $length || $value > (PHP_INT_MAX >> 7)) {
                return null;
            }

            $value++;
            $byte = ord($contents[$offset]);
            $offset++;
            $value = ($value << 7) + ($byte & 0x7F);
        }

        return $value;
    }
}
