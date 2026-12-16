<?php

declare(strict_types=1);

namespace Lapis\Backup;

use Lapis\Content\ScheduledPublishing;
use Lapis\Database\Db;
use Lapis\Database\Dump;
use Lapis\Database\Migrations\LapisMigrations;
use Lapis\Events\BackupCreated;
use Lapis\Http\PageCache;
use Lapis\LapisConfig;
use Lapis\Paths;
use Lapis\Routing\LoaderCache;
use Lapis\Support\Files;
use RuntimeException;
use Tempest\Container\Singleton;
use Tempest\Database\Config\DatabaseDialect;

use function array_diff;
use function array_fill;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_slice;
use function array_values;
use function basename;
use function bin2hex;
use function count;
use function dirname;
use function filemtime;
use function filesize;
use function gmdate;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_string;
use function max;
use function preg_match;
use function preg_replace;
use function random_bytes;
use function rename;
use function rsort;
use function str_ends_with;
use function str_starts_with;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Support\Filesystem\create_directory;
use function Tempest\Support\Filesystem\delete_directory;
use function unlink;
use function usort;

/**
 * @internal Creates, lists, locates, and restores backups in storage/backups.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,excessive-parameter-list,too-many-methods backup creation, archive export, schema check, restore and cache invalidation.
final readonly class BackupService
{
    /** The name start of automatic (daily) backups, the ones pruned. */
    public const string AUTO_PREFIX = 'lapis-';

    /** All backup dependencies, autowired. */
    public function __construct(
        private Db $db,
        private Paths $paths,
        private PageCache $cache,
        private LoaderCache $loaderCache,
        private ScheduledPublishing $scheduling,
        private LapisMigrations $migrations,
        private LapisConfig $config,
        private BackupArchive $archive,
    ) {}

    /**
     * Creates a backup (.tar.gz or database-only .sqlite/.json) and prunes old automatic backups.
     *
     * @return array{path: string, pruned: list<string>}
     *
     * @throws RuntimeException
     */
    // @mago-expect lint:no-boolean-flag-parameter mirrors `./lapis backup --uploads=false`.
    public function create(?string $name = null, bool $uploads = true): array
    {
        $auto = null === $name;
        $base = $auto
            ? self::AUTO_PREFIX . gmdate('Ymd-His', now()->getTimestamp()->getSeconds())
            : self::fileName($name);
        $dir = $this->paths->storage('backups');

        create_directory($dir, permissions: 0o775);

        $snapshot = null;

        try {
            $snapshot = Dump::write($this->db, $dir . '/.snapshot-' . bin2hex(random_bytes(4)));
            $extension = str_ends_with($snapshot, '.json') ? 'json' : 'sqlite';
            $target = $uploads ? "{$dir}/{$base}.tar.gz" : "{$dir}/{$base}.{$extension}";

            if ($uploads) {
                $this->archive->pack($snapshot, $target, "database.{$extension}", $this->paths->uploads());
            }

            $renamed = $uploads || rename($snapshot, $target);

            if (! $renamed) {
                throw new RuntimeException("Cannot write {$target}.");
            }
        } finally {
            null !== $snapshot && is_file($snapshot) && unlink($snapshot);
        }

        $pruned = $auto ? $this->prune() : [];
        event(new BackupCreated($target, basename($target), (int) filesize($target), now()->getTimestamp()->getSeconds()));

        return ['path' => $target, 'pruned' => $pruned];
    }

    /**
     * Writes a `.tar.gz` backup archive (database snapshot plus optional uploads) to an explicit path
     * without modifying automatic backup retention or firing BackupCreated.
     *
     * @throws RuntimeException
     */
    // @mago-expect lint:no-boolean-flag-parameter mirrors `POST /_lapis/api/backup/download` (`uploads`).
    public function createArchive(string $targetTarGz, bool $uploads = true): void
    {
        $dir = dirname($targetTarGz);
        create_directory($dir, permissions: 0o775);

        $snapshot = null;

        try {
            $snapshot = Dump::write($this->db, $dir . '/.snapshot-' . bin2hex(random_bytes(4)));
            $extension = str_ends_with($snapshot, '.json') ? 'json' : 'sqlite';
            $this->archive->pack($snapshot, $targetTarGz, "database.{$extension}", $uploads ? $this->paths->uploads() : null);
        } finally {
            null !== $snapshot && is_file($snapshot) && unlink($snapshot);
        }
    }

    /**
     * Uploads a backup to backupOffsite, then keeps the newest backupKeep automatic backups there.
     *
     * @return list<string> the deleted names
     *
     * @throws RuntimeException
     */
    public function pushOffsite(string $file): array
    {
        $target = $this->config->backupOffsite ?? throw new RuntimeException('No offsite target: set backupOffsite in lapis.config.php.');
        $target->upload($file, basename($file));

        // Only names Lapis made (lapis-20261215-030000.tar.gz), newest first: never a file of someone else's.
        $auto = array_values(array_filter(
            $target->list(),
            static fn (string $name): bool => 1 === preg_match('/^' . self::AUTO_PREFIX . '\d{8}-\d{6}\.(tar\.gz|sqlite|json)$/', $name),
        ));
        rsort($auto);
        $deleted = [];

        foreach (array_slice($auto, max(1, $this->config->backupKeep)) as $old) {
            $target->delete($old);
            $deleted[] = $old;
        }

        return $deleted;
    }

    /**
     * Restores the database and uploaded files from an existing backup file, then flushes caches.
     *
     * @return array{uploads: int, skipped: list<string>}
     *
     * @throws RuntimeException
     */
    public function restore(string $file): array
    {
        $tmp = $this->paths->storage('backups', '.restore-' . bin2hex(random_bytes(4)));
        $uploads = 0;
        $skipped = [];

        try {
            $database = $file;

            if (str_ends_with($file, '.tar.gz')) {
                $this->archive->extract($file, $tmp);
                $json = is_file("{$tmp}/database.json");
                $database = $json ? "{$tmp}/database.json" : "{$tmp}/database.sqlite";
            }

            $this->restoreDatabase($database);

            $isDir = is_dir("{$tmp}/uploads");

            if ($isDir) {
                $restored = $this->archive->restoreUploads("{$tmp}/uploads", $this->paths->uploads(), $this->config->uploadExtensions);
                $uploads = $restored['count'];
                $skipped = $restored['skipped'];
            }
        } finally {
            $isDir = is_dir($tmp);

            if ($isDir) {
                delete_directory($tmp);
            }
        }

        $this->cache->flush();
        $this->loaderCache->flush();
        $this->scheduling->refresh();

        return ['uploads' => $uploads, 'skipped' => $skipped];
    }

    /** The backup file a name means: a path, or a name in storage/backups with or without extension. */
    public function find(string $name): ?string
    {
        $isFile = is_file($name);

        if ($isFile) {
            return $name;
        }

        $base = preg_replace('/\.(tar\.gz|sqlite|json)$/', replacement: '', subject: basename($name));

        foreach (['.tar.gz', '.sqlite', '.json'] as $extension) {
            $file = $this->paths->storage('backups', $base . $extension);
            $exists = is_file($file);

            if ($exists) {
                return $file;
            }
        }

        return null;
    }

    /**
     * The backups in storage/backups (archives, and database-only .sqlite and .json), newest first.
     *
     * @return list<string>
     */
    public static function files(Paths $paths): array
    {
        $files = [];

        // Not GLOB_BRACE: musl (Alpine) has none.
        foreach (['tar.gz', 'sqlite', 'json'] as $extension) {
            foreach (Files::glob($paths->storage("backups/*.{$extension}")) as $file) {
                $files[] = $file;
            }
        }

        usort($files, static fn (string $a, string $b): int => [filemtime($b), $b] <=> [filemtime($a), $a]);

        return $files;
    }

    /** @throws RuntimeException */
    private function restoreDatabase(string $file): void
    {
        $isFile = is_file($file);

        if (! $isFile) {
            throw new RuntimeException('The backup has no database.');
        }

        $dump = Dump::open($file);
        $this->refuseNewerSchema($dump);

        // Only tables this site has, and of those the columns present in both: an
        // older backup restores into a newer schema. Not the migrations table: it
        // says what this installation's schema is, and an older list would run
        // migrations again on tables that have them.
        $current = $this->db->tables();
        $tables = array_values(array_diff(array_intersect($dump->tables(), $current), ['migrations']));

        // One transaction: visitors see either the old or the restored content.
        $this->db->transaction(
            /** @throws RuntimeException */
            function () use ($dump, $tables): void {
                foreach ($tables as $table) {
                    $columns = array_intersect($dump->columns($table), $this->db->columns($table));

                    if ([] === $columns) {
                        continue;
                    }

                    $quoted = $this->db->quote($table);
                    $insert =
                        "INSERT INTO {$quoted} ("
                        . implode(', ', array_map($this->db->quote(...), $columns))
                        . ') VALUES ('
                        . implode(', ', array_fill(0, count($columns), value: '?'))
                        . ')';
                    $this->db->run("DELETE FROM {$quoted}");

                    foreach ($dump->rows($table) as $row) {
                        $this->db->run($insert, array_map(static fn (string $c): mixed => $row[$c] ?? null, $columns));
                    }

                    // PostgreSQL's sequences do not follow ids inserted by hand (SQLite and MySQL do).
                    if (DatabaseDialect::POSTGRESQL === $this->db->dialect() && in_array('id', $columns, strict: true)) {
                        $this->db->run("SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM {$quoted}), 0) + 1, false)", [$table]);
                    }
                }
            },
        );
    }

    /**
     * Keeps the newest automatic backups; returns deleted basenames.
     *
     * @return list<string>
     */
    private function prune(): array
    {
        $deleted = [];
        $auto = array_values(array_filter(self::files($this->paths), static fn (string $f): bool => str_starts_with(basename($f), self::AUTO_PREFIX)));

        foreach (array_slice($auto, max(1, $this->config->backupKeep)) as $old) {
            unlink($old);
            $deleted[] = basename($old);
        }

        return $deleted;
    }

    /**
     * A backup with migrations this installation does not have is from a newer
     * Lapis, plugin or site: restoring it would leave its data without its schema.
     *
     * @throws RuntimeException
     */
    private function refuseNewerSchema(Dump $dump): void
    {
        $known = $this->migrations->names();
        $saved = [];
        $tables = $dump->tables();

        foreach (in_array('migrations', $tables, strict: true) ? $dump->rows('migrations') : [] as $row) {
            $saved[] = is_string($row['name'] ?? null) ? $row['name'] : '';
        }

        $unknown = array_values(array_diff($saved, $known));

        if ([] !== $unknown) {
            throw new RuntimeException(
                'The backup is from a newer version: it has migrations this site does not ('
                . implode(', ', array_slice($unknown, offset: 0, length: 5))
                . '). Update Lapis, the plugins or the site first.',
            );
        }
    }

    /** A backup name as a file name: letters, digits, - and _ only. */
    private static function fileName(string $name): string
    {
        $file = (string) preg_replace('/[^a-z0-9_-]+/i', replacement: '-', subject: $name);

        return '' === $file ? 'backup' : $file;
    }
}
