<?php

declare(strict_types=1);

namespace Lapis\Database;

use JsonException;
use PDO;
use PDOStatement;
use RuntimeException;
use Tempest\Database\Config\DatabaseDialect;

use function array_combine;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function fclose;
use function file_get_contents;
use function fopen;
use function fwrite;
use function is_array;
use function is_file;
use function is_scalar;
use function json_decode;
use function json_encode;
use function str_ends_with;
use function str_replace;
use function strval;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * @internal A consistent copy of the database for a backup, and a reader of one.
 *
 * SQLite: the database file itself (VACUUM INTO), database.sqlite in an archive.
 * MySQL, PostgreSQL: the tables as JSON (database.json), read inside one
 * consistent read-only transaction. Either one restores into any of the three:
 * a backup from SQLite is also how a site moves to MySQL or PostgreSQL.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect writes and reads a database copy (SQLite file or JSON): both directions share the format and its checks.
final class Dump
{
    /** @var array<string, array{columns: list<string>, rows: list<list<mixed>>}>|null a JSON dump, read at once */
    private ?array $json = null;

    /** The SQLite copy being written, null for a JSON dump. */
    private ?PDO $sqlite = null;

    /** Only the static methods are used. */
    private function __construct() {}

    /**
     * Writes the copy next to $base (no extension) and returns its file: base.sqlite or base.json.
     *
     * @throws RuntimeException the file cannot be written, or the database fails (PDOException is one)
     */
    public static function write(Db $db, string $base): string
    {
        if (DatabaseDialect::SQLITE === $db->dialect()) {
            // VACUUM INTO gives a consistent snapshot even while the site is in use.
            $db->run('VACUUM INTO ?', ["{$base}.sqlite"]);

            return "{$base}.sqlite";
        }

        $file = "{$base}.json";
        $out = fopen($file, mode: 'w');

        if (false === $out) {
            throw new RuntimeException("Cannot write {$file}.");
        }

        $db->run(DatabaseDialect::MYSQL === $db->dialect() ? 'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY' : 'BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');

        try {
            fwrite($out, data: '{"lapis_dump":1,"tables":{');
            $first = true;

            foreach ($db->tables() as $table) {
                $columns = $db->columns($table);
                fwrite($out, ($first ? '' : ',') . self::json($table) . ':{"columns":' . self::json($columns) . ',"rows":[');
                $first = false;
                $comma = '';

                foreach ($db->all("SELECT * FROM {$db->quote($table)}") as $row) {
                    fwrite($out, $comma . self::json(array_map(static fn (string $c): mixed => $row[$c] ?? null, $columns)));
                    $comma = ',';
                }

                fwrite($out, data: ']}');
            }

            fwrite($out, data: '}}');
        } finally {
            $db->run('COMMIT');
            fclose($out);
        }

        return $file;
    }

    /**
     * A dump to restore from: a .sqlite file or a .json one.
     *
     * @throws RuntimeException the file is not a readable dump
     */
    public static function open(string $file): self
    {
        $exists = is_file($file);

        if (! $exists) {
            throw new RuntimeException("Backup file not found: {$file}");
        }

        $dump = new self();

        if (str_ends_with($file, '.json')) {
            $dump->json = self::tablesOf((string) file_get_contents($file));

            return $dump;
        }

        $dump->sqlite = new PDO("sqlite:{$file}", options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        return $dump;
    }

    /**
     * @return list<string>
     *
     * @throws RuntimeException
     */
    public function tables(): array
    {
        if (null !== $this->json) {
            return array_keys($this->json);
        }

        return self::strings($this->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * @return list<string>
     *
     * @throws RuntimeException
     */
    public function columns(string $table): array
    {
        if (null !== $this->json) {
            return $this->json[$table]['columns'] ?? [];
        }

        return self::strings($this->query('PRAGMA table_info("' . str_replace('"', replace: '""', subject: $table) . '")')->fetchAll(PDO::FETCH_COLUMN, 1));
    }

    /**
     * @return iterable<array<string, mixed>> the table's rows, column => value
     *
     * @throws RuntimeException
     */
    public function rows(string $table): iterable
    {
        if (null !== $this->json) {
            $columns = $this->columns($table);
            $expected = count($columns);

            foreach ($this->json[$table]['rows'] ?? [] as $values) {
                if (count($values) !== $expected) {
                    throw new RuntimeException("Invalid backup row in table {$table}.");
                }

                yield array_combine($columns, $values);
            }

            return;
        }

        $statement = $this->query('SELECT * FROM "' . str_replace('"', replace: '""', subject: $table) . '"');

        $statement->setFetchMode(PDO::FETCH_ASSOC);

        /** @var array<string, mixed> $row */
        foreach ($statement as $row) {
            yield $row;
        }
    }

    /** @throws RuntimeException no SQLite dump, or the query fails (PDOException is one) */
    private function query(string $sql): PDOStatement
    {
        $sqlite = $this->sqlite ?? throw new RuntimeException('No SQLite dump is open.');

        $statement = $sqlite->query($sql);

        return false === $statement ? throw new RuntimeException('The backup\'s database.sqlite is not readable.') : $statement;
    }

    /**
     * JSON, Unicode and slashes as they are.
     *
     * @throws RuntimeException
     */
    private static function json(mixed $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Cannot encode database dump as JSON.', previous: $e);
        }
    }

    /**
     * The tables of a JSON dump, checked: names, columns and rows.
     *
     * @return array<string, array{columns: list<string>, rows: list<list<mixed>>}>
     *
     * @throws RuntimeException
     */
    private static function tablesOf(string $contents): array
    {
        try {
            /** @var mixed $data */
            $data = json_decode($contents, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('The backup\'s database.json is not readable.');
        }

        $tables = [];
        /** @var mixed $list */
        $list = is_array($data) ? $data['tables'] ?? null : null;

        if (! is_array($list)) {
            throw new RuntimeException('The backup\'s database.json has no tables.');
        }

        /** @var mixed $table */
        foreach ($list as $name => $table) {
            if (! is_array($table) || ! is_array($table['columns'] ?? null) || ! is_array($table['rows'] ?? null)) {
                throw new RuntimeException("The backup's database.json has a broken table: {$name}.");
            }

            $tables[(string) $name] = [
                'columns' => self::strings($table['columns']),
                'rows' => array_values(array_map(array_values(...), array_filter($table['rows'], is_array(...)))),
            ];
        }

        return $tables;
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_map(strval(...), array_filter($values, is_scalar(...))));
    }
}
