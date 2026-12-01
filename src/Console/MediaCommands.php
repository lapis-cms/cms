<?php

declare(strict_types=1);

namespace Lapis\Console;

use FilesystemIterator;
use Lapis\Content\MediaLibrary;
use Lapis\Database\Db;
use Lapis\Http\PageCache;
use Lapis\Media\Variants;
use Lapis\Paths;
use Lapis\Seo\OgImage;
use Lapis\Support\SvgSanitizer;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function array_column;
use function array_flip;
use function array_key_exists;
use function array_slice;
use function count;
use function file_get_contents;
use function file_put_contents;
use function filesize;
use function is_dir;
use function is_file;
use function pathinfo;
use function preg_match;
use function round;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function unlink;

use const LOCK_EX;

// @mago-expect lint:cyclomatic-complexity,kan-defect media:regenerate, media:clean and media:stats, grouped as Tempest groups commands.
final readonly class MediaCommands
{
    /** The console, the database, the site's folders, the media library and the page cache. */
    public function __construct(
        private Console $console,
        private Db $db,
        private Paths $paths,
        private MediaLibrary $media,
        private PageCache $cache,
    ) {}

    /** Deletes all image variants; pages make them again on their next visit. */
    #[ConsoleCommand(name: 'media:regenerate', description: 'Deletes all image variants; pages make them again on their next visit')]
    public function regenerate(): void
    {
        $count = $this->deleteVariants(static fn (): bool => true);
        $this->cache->flush();

        $this->console->success("{$count} variants deleted. Pages create them again when next opened.");
    }

    /** Removes stale image variants and lists (or deletes) files missing from the media library. */
    #[ConsoleCommand(name: 'media:prune', description: 'Removes stale image variants and lists (or deletes) files missing from the media library')]
    // @mago-expect lint:no-boolean-flag-parameter a console flag: Tempest hands it over as a bool parameter.
    public function prune(bool $orphans = false): void
    {
        $focus = [];

        /** @var list<array{path: string, focus_x: float|int|string, focus_y: float|int|string}> $rows */
        $rows = $this->db->all('SELECT path, focus_x, focus_y FROM uploads');

        foreach ($rows as $row) {
            $info = pathinfo($row['path']);
            $dirname = $info['dirname'] ?? '.';
            $focus[('.' === $dirname ? '' : "{$dirname}/") . $info['filename']] = sprintf(
                'f%02d%02d',
                (int) round((float) $row['focus_x'] * 99),
                (int) round((float) $row['focus_y'] * 99),
            );
        }

        // A variant is stale when its original is gone or it was cut for an old focus point.
        $count = $this->deleteVariants(static function (string $relative) use ($focus): bool {
            $m = [];

            $matched = 1 === preg_match('#^(.*)--.*-(f\d{4})\.\w+$#', $relative, $m);

            if (! $matched) {
                return true;
            }

            return ($focus[$m[1] ?? ''] ?? null) !== ($m[2] ?? '');
        });

        $this->console->success("{$count} stale variants deleted.");

        /** @var list<string> $paths */
        $paths = array_column($this->db->all('SELECT path FROM uploads'), 'path');
        $known = array_flip($paths);
        $lost = [];

        foreach ($this->files($this->paths->uploads()) as $relative) {
            if (str_starts_with($relative, Variants::DIR . '/') || str_starts_with($relative, OgImage::DIR . '/') || array_key_exists($relative, $known)) {
                continue;
            }

            $lost[] = $relative;
        }

        if ([] === $lost) {
            return;
        }

        $this->console->writeln(count($lost) . ' files in storage/uploads are not in the media library:');

        foreach (array_slice($lost, offset: 0, length: 50) as $relative) {
            $this->console->writeln("  {$relative}");
        }

        if ($orphans) {
            foreach ($lost as $relative) {
                unlink($this->paths->uploads($relative));
            }
        }

        $this->console->writeln($orphans ? '  deleted.' : '  Delete them: ./lapis media:prune --orphans');
    }

    /**
     * Runs every uploaded SVG through the current sanitizer again: files uploaded
     * before a stricter version came out were cleaned by the older rules.
     */
    #[ConsoleCommand(name: 'media:clean-svg', description: 'Cleans every uploaded SVG again with the current sanitizer (--dry-run: only list)')]
    // @mago-expect lint:no-boolean-flag-parameter a console flag: Tempest hands it over as a bool parameter.
    public function cleanSvg(bool $dryRun = false): ExitCode
    {
        $changed = 0;
        $broken = [];
        /** @var list<array{id: int|string, path: string}> $files */
        $files = $this->db->all("SELECT id, path FROM uploads WHERE lower(path) LIKE '%.svg' ORDER BY id");

        foreach ($files as $row) {
            $file = $this->paths->uploads($row['path']);

            $isFile = is_file($file);

            if (! $isFile) {
                continue;
            }

            $original = (string) file_get_contents($file);

            try {
                $clean = SvgSanitizer::clean($original);
            } catch (RuntimeException $exception) {
                $broken[] = "/uploads/{$row['path']}: {$exception->getMessage()}";

                continue;
            }

            if ($clean === $original) {
                continue;
            }

            $changed++;
            $this->console->writeln(($dryRun ? '  would change: ' : '  cleaned: ') . "/uploads/{$row['path']}");

            if (! $dryRun) {
                file_put_contents($file, $clean, LOCK_EX);
                $this->db->update('uploads', ['size' => strlen($clean), 'updated_at' => Db::now()], 'id = ?', [(int) $row['id']]);
            }
        }

        foreach ($broken as $line) {
            $this->console->error("  not a safe SVG, left as it is (replace or delete it in the media library): {$line}");
        }

        if ($changed > 0 && ! $dryRun) {
            $this->cache->flush();
        }

        $this->console->success(sprintf('%d SVG files checked, %d %s.', count($files), $changed, $dryRun ? 'would change' : 'cleaned'));

        return [] === $broken ? ExitCode::SUCCESS : ExitCode::ERROR;
    }

    /** Storage used by uploads and their variants. */
    #[ConsoleCommand(name: 'media:stats', description: 'Storage used by uploads and their variants')]
    public function stats(): void
    {
        $originals = (int) $this->db->value('SELECT COALESCE(SUM(size), 0) FROM uploads');
        $count = (int) $this->db->value('SELECT COUNT(*) FROM uploads');
        $variants = 0;
        $variantCount = 0;

        foreach ($this->files($this->paths->uploads(Variants::DIR)) as $relative) {
            $variants += (int) filesize($this->paths->uploads(Variants::DIR, $relative));
            $variantCount++;
        }

        $unused = 0;

        /** @var list<int|string> $ids */
        $ids = array_column($this->db->all('SELECT id FROM uploads'), 'id');

        foreach ($ids as $id) {
            $usages = $this->media->usages((int) $id);
            $unused += [] === $usages ? 1 : 0;
        }

        $this->console->keyValue('Originals', "{$count} files · " . self::size($originals));
        $this->console->keyValue('Variants', "{$variantCount} files · " . self::size($variants));
        $this->console->keyValue('Unused files', (string) $unused);
    }

    /** @param callable(string): bool $shouldDelete */
    private function deleteVariants(callable $shouldDelete): int
    {
        $count = 0;
        $dir = $this->paths->uploads(Variants::DIR);

        foreach ($this->files($dir) as $relative) {
            $delete = $shouldDelete($relative);

            if (! $delete) {
                continue;
            }

            unlink("{$dir}/{$relative}");
            $count++;
        }

        return $count;
    }

    /** @return list<string> paths relative to $dir */
    private function files(string $dir): array
    {
        $isDir = is_dir($dir);

        if (! $isDir) {
            return [];
        }

        $files = [];

        /** @var SplFileInfo $item */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $item) {
            $isFile = $item->isFile();

            if (! $isFile) {
                continue;
            }

            $files[] = substr($item->getPathname(), strlen($dir) + 1);
        }

        return $files;
    }

    /** A byte count for people: 1.2 MB. */
    private static function size(int $bytes): string
    {
        return $bytes >= 1_048_576 ? round($bytes / 1_048_576, precision: 1) . ' MB' : round($bytes / 1024) . ' kB';
    }
}
