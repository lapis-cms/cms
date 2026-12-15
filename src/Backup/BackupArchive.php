<?php

declare(strict_types=1);

namespace Lapis\Backup;

use BadMethodCallException;
use FilesystemIterator;
use Lapis\Media\Variants;
use Lapis\Seo\OgImage;
use Phar;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tempest\Container\Singleton;

use function bin2hex;
use function ceil;
use function copy;
use function dirname;
use function gzclose;
use function gzeof;
use function gzopen;
use function gzread;
use function in_array;
use function is_dir;
use function is_file;
use function min;
use function octdec;
use function random_bytes;
use function rename;
use function str_contains;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;
use function unlink;

/**
 * @internal Packs, validates, and extracts `.tar.gz` backup archives.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect raw tar inspection and tree copy checks stay together for archive safety.
final readonly class BackupArchive
{
    /**
     * Packs the database snapshot and optional original uploads into $targetTarGz atomically,
     * skipping regenerated variants (`_variants/`) and Open Graph images (`_og/`).
     *
     * @throws RuntimeException
     */
    public function pack(string $snapshot, string $targetTarGz, string $databaseName, ?string $uploadsDir = null): void
    {
        $tmpBase = dirname($targetTarGz) . '/.pack-' . bin2hex(random_bytes(4));
        $tmpTar = "{$tmpBase}.tar";
        $tmpGz = "{$tmpBase}.tar.gz";
        $done = false;

        try {
            $tar = new PharData($tmpTar);
            $tar->addFile($snapshot, $databaseName);

            $hasUploads = null !== $uploadsDir && is_dir($uploadsDir);

            if ($hasUploads) {
                $skipPrefixes = [Variants::DIR . '/', OgImage::DIR . '/'];

                /** @var SplFileInfo $item */
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadsDir, FilesystemIterator::SKIP_DOTS)) as $item) {
                    $isFile = $item->isFile();
                    $relative = substr($item->getPathname(), strlen($uploadsDir) + 1);

                    if (! $isFile || self::startsWithAny($relative, $skipPrefixes)) {
                        continue;
                    }

                    $tar->addFile($item->getPathname(), "uploads/{$relative}");
                }
            }

            $tar->compress(Phar::GZ);
            unset($tar);

            $renamed = rename($tmpGz, $targetTarGz);

            if (! $renamed) {
                throw new RuntimeException("Cannot write {$targetTarGz}.");
            }

            $done = true;
        } catch (BadMethodCallException $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        } finally {
            foreach ([$tmpTar, $done ? '' : $tmpGz] as $leftover) {
                $exists = '' !== $leftover && is_file($leftover);

                if ($exists) {
                    unlink($leftover);
                }
            }
        }
    }

    /**
     * Validates a `.tar.gz` archive against links and path traversal, then extracts it to $destination.
     *
     * @throws RuntimeException
     */
    public function extract(string $archiveFile, string $destination): void
    {
        self::checkTarEntries($archiveFile);

        try {
            $archive = new PharData($archiveFile);
            self::checkArchive($archive);
            $archive->extractTo($destination);
        } catch (BadMethodCallException $e) {
            throw new RuntimeException($e->getMessage(), previous: $e);
        }
    }

    /**
     * Copies restored upload files into place: no links, and only allowed upload extensions.
     *
     * @param list<string> $uploadExtensions
     * @return array{count: int, skipped: list<string>}
     */
    public function restoreUploads(string $from, string $to, array $uploadExtensions): array
    {
        $count = 0;
        $skipped = [];
        $allowed = [...$uploadExtensions, 'webp', 'avif', 'png', 'jpg', 'jpeg'];

        /** @var SplFileInfo $item */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS)) as $item) {
            $file = $item->isFile();
            $link = $item->isLink();

            if (! $file || $link) {
                continue;
            }

            $relative = substr($item->getPathname(), strlen($from) + 1);
            $allowedType = in_array(strtolower($item->getExtension()), $allowed, strict: true);

            if (! $allowedType) {
                $skipped[] = "uploads/{$relative}";

                continue;
            }

            $target = "{$to}/{$relative}";
            create_directory_for_file($target, permissions: 0o775);
            copy($item->getPathname(), $target);
            $count++;
        }

        return ['count' => $count, 'skipped' => $skipped];
    }

    /**
     * Walks the raw POSIX tar headers inside a .tar.gz to reject symlinks, hardlinks
     * and device nodes before PharData extracts anything.
     *
     * @throws RuntimeException
     */
    private static function checkTarEntries(string $file): void
    {
        $stream = gzopen($file, mode: 'rb');

        if (false === $stream) {
            throw new RuntimeException('Cannot read backup archive.');
        }

        try {
            $eof = gzeof($stream);

            while (! $eof) {
                $header = gzread($stream, length: 512);

                if (false === $header || strlen($header) < 512 || '' === trim($header, characters: "\0")) {
                    break;
                }

                $type = $header[156];

                if (in_array($type, ['1', '2', '3', '4', '6'], strict: true)) {
                    $name = trim(substr($header, offset: 0, length: 100), characters: "\0");

                    throw new RuntimeException("Unexpected link in the backup, nothing was restored: {$name}");
                }

                $size = (int) octdec(trim(substr($header, offset: 124, length: 12), characters: " \0"));
                $padded = $size > 0 ? (int) (ceil($size / 512) * 512) : 0;

                while ($padded > 0) {
                    $chunk = gzread($stream, min($padded, 65_536));

                    if (false === $chunk || '' === $chunk) {
                        break;
                    }

                    $padded -= strlen($chunk);
                }

                $eof = gzeof($stream);
            }
        } finally {
            gzclose($stream);
        }
    }

    /**
     * A backup may come from elsewhere: only database.sqlite (or .json) and uploads/…,
     * no absolute paths, no "..".
     *
     * @throws RuntimeException
     */
    private static function checkArchive(PharData $archive): void
    {
        $prefix = "phar://{$archive->getPath()}/";

        /** @var SplFileInfo $entry */
        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $name = substr($entry->getPathname(), strlen($prefix));
            $isLink = $entry->isLink();

            if ($isLink) {
                throw new RuntimeException("Unexpected link in the backup, nothing was restored: {$name}");
            }

            if (
                str_contains($name, '..')
                || str_starts_with($name, '/')
                || str_contains($name, '\\')
                || ! in_array($name, ['database.sqlite', 'database.json'], strict: true) && ! str_starts_with($name, 'uploads/')
            ) {
                throw new RuntimeException("Unexpected file in the backup, nothing was restored: {$name}");
            }
        }
    }

    /**
     * @param list<string> $prefixes
     *
     * @pure
     */
    private static function startsWithAny(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
