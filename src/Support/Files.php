<?php

declare(strict_types=1);

namespace Lapis\Support;

use RuntimeException;
use Tempest\Support\Filesystem\Exceptions\FilesystemException;

use function bin2hex;
use function file_put_contents;
use function filemtime;
use function glob;
use function is_dir;
use function is_file;
use function random_bytes;
use function realpath;
use function rename;
use function scandir;
use function strlen;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function Tempest\Support\Filesystem\delete_directory;
use function Tempest\Support\Filesystem\ensure_directory_empty;
use function Tempest\Support\Filesystem\move;
use function umask;
use function unlink;

use const GLOB_ONLYDIR;

/** @internal The filesystem calls that answer false on an error, without the false. */
final class Files
{
    /**
     * The paths matching a pattern; none when there are none or on an error.
     *
     * @return list<string>
     */
    public static function glob(string $pattern, int $flags = 0): array
    {
        $paths = glob($pattern, $flags);

        return false === $paths ? [] : $paths;
    }

    /**
     * The entries of a folder (. and .. included); none when it cannot be read.
     *
     * @return list<string>
     */
    public static function scan(string $directory): array
    {
        $entries = scandir($directory);

        return false === $entries ? [] : $entries;
    }

    /** When a file last changed (a Unix time), 0 for no file. */
    public static function modified(string $file): int
    {
        $exists = is_file($file);

        return $exists ? (int) filemtime($file) : 0;
    }

    /** The absolute path with links resolved; the path as given when it does not exist. */
    public static function real(string $path): string
    {
        $real = realpath($path);

        return false === $real ? $path : $real;
    }

    /**
     * Keep signing keys private even while the temporary file is being written.
     *
     * @throws RuntimeException if the file cannot be written
     */
    public static function writePrivate(string $file, string $contents): void
    {
        $previous = umask(0o077);

        try {
            $written = self::writeAtomic($file, $contents);

            if (! $written) {
                throw new RuntimeException("Cannot write private file: {$file}");
            }
        } finally {
            umask($previous);
        }
    }

    /**
     * Deletes a folder that requests may be writing to (they make it again). Deleting it in place fails when a file lands
     * in it meanwhile ("directory not empty"), so it is moved aside in one step first.
     */
    public static function deleteDirectory(string $directory): void
    {
        $exists = is_dir($directory);

        if (! $exists) {
            return;
        }

        try {
            move($directory, $directory . '.old-' . bin2hex(random_bytes(4)));
        } catch (FilesystemException) {
            $there = is_dir($directory);

            // It cannot be moved (a mount of its own), unless another run has just done so.
            if ($there) {
                ensure_directory_empty($directory);

                return;
            }
        }

        foreach (self::glob("{$directory}.old-*", GLOB_ONLYDIR) as $old) {
            try {
                delete_directory($old);
            } catch (FilesystemException) {
                continue; // A write already under way landed in it: the next run clears the rest.
            }
        }
    }

    /** Writes $contents via a temp file in the same folder and swaps it into place. */
    public static function writeAtomic(string $file, string $contents): bool
    {
        create_directory_for_file($file, permissions: 0o775);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $done = false;

        try {
            $written = file_put_contents($tmp, $contents);
            $done = strlen($contents) === $written && rename($tmp, $file);
        } finally {
            $leftover = ! $done && is_file($tmp);

            if ($leftover) {
                unlink($tmp);
            }
        }

        return $done;
    }
}
