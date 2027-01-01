<?php

declare(strict_types=1);

namespace Qiick\Excubia\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/** Owns temporary fixture trees created by the current Pest process. */
final class TemporaryProjectService
{
    /** @var array<int, string> */
    private static array $roots = [];

    /**
     * Register ownership before writing fixtures so partial setup is cleaned up too.
     *
     * @param  array<string, string>  $files  paths relative to the project root and their contents
     */
    public static function create(array $files): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'excubia-'.bin2hex(random_bytes(4));

        if (! mkdir($root, 0700)) {
            throw new RuntimeException('Could not create a temporary project.');
        }

        self::$roots[] = $root;

        foreach ($files as $name => $contents) {
            $path = $root.DIRECTORY_SEPARATOR.$name;
            $directory = dirname($path);

            if (! is_dir($directory) && ! mkdir($directory, 0777, true) && ! is_dir($directory)) {
                throw new RuntimeException('Could not create '.$directory.'.');
            }

            file_put_contents($path, $contents);
        }

        return $root;
    }

    /** Remove owned roots and unlink fixture symlinks without following them. */
    public static function cleanUp(): void
    {
        foreach (self::$roots as $index => $root) {
            if (is_link($root)) {
                unlink($root);
            } elseif (is_dir($root)) {
                $entries = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST,
                );

                foreach ($entries as $entry) {
                    if ($entry->isDir() && ! $entry->isLink()) {
                        rmdir($entry->getPathname());
                    } else {
                        unlink($entry->getPathname());
                    }
                }

                rmdir($root);
            }

            unset(self::$roots[$index]);
        }
    }
}
