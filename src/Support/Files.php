<?php

declare(strict_types=1);

namespace Lapis\Support;

use RuntimeException;

use function bin2hex;
use function file_put_contents;
use function filemtime;
use function glob;
use function is_file;
use function random_bytes;
use function realpath;
use function rename;
use function scandir;
use function strlen;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function umask;
use function unlink;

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
