<?php

declare(strict_types=1);

namespace Lapis\Database;

use Tempest\Container\Singleton;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\Database;
use Tempest\Database\Query;
use Throwable;

use function array_column;
use function array_fill;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function gmdate;
use function implode;
use function in_array;
use function is_int;
use function max;
use function preg_replace_callback;
use function sprintf;
use function str_replace;
use function Tempest\Clock\now;

/**
 * Thin convenience layer over Tempest's database for raw SQL.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the thin SQL layer every repository uses: dialect differences in one place.
final class Db
{
    /** Tempest's database and its config (the dialect). */
    public function __construct(
        private readonly Database $database,
        private readonly DatabaseConfig $config,
    ) {}

    /**
     * SQLite, MySQL or PostgreSQL: Lapis's SQL is the same, these few differ.
     *
     * @mutation-free
     */
    public function dialect(): DatabaseDialect
    {
        return $this->config->dialect;
    }

    /** An identifier as the database quotes it (`key` and `schema` are reserved on MySQL). */
    public function quote(string $identifier): string
    {
        return $this->dialect()->quoteIdentifier($identifier);
    }

    /** @return list<string> the tables of this database */
    public function tables(): array
    {
        $sql = match ($this->dialect()) {
            DatabaseDialect::SQLITE => "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            DatabaseDialect::MYSQL => 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = DATABASE()',
            DatabaseDialect::POSTGRESQL => 'SELECT table_name AS name FROM information_schema.tables WHERE table_schema = current_schema()',
        };

        return array_values(array_map(strval(...), array_column($this->all($sql), 'name')));
    }

    /** Whether the table exists. */
    public function tableExists(string $table): bool
    {
        return in_array($table, $this->tables(), strict: true);
    }

    /**
     * Inserts a row, or updates the one with the same key. $update lists the
     * columns that take the new value, or maps a column to an expression in
     * which :new.column is the value that was to be inserted and :old.column
     * the stored one (a bare column name is ambiguous on MySQL and
     * PostgreSQL). MySQL applies the assignments in order, each seeing the
     * ones before.
     *
     * @param array<string, mixed> $values
     * @param list<string> $keys the unique key the conflict is on
     * @param array<int|string, string> $update
     */
    public function upsert(string $table, array $values, array $keys, array $update): void
    {
        $mysql = DatabaseDialect::MYSQL === $this->dialect();
        $assignments = [];

        foreach ($update as $column => $expression) {
            [$column, $expression] = is_int($column) ? [$expression, ":new.{$expression}"] : [$column, $expression];
            $expression = (string) preg_replace_callback(
                '/:(new|old)\\.(\\w+)/',
                /** @param array<array-key, string> $m */
                fn (array $m): string => (
                    match (true) {
                        'old' === ($m[1] ?? '') => "{$this->quote($table)}.",
                        $mysql => 'new.',
                        default => 'excluded.',
                    } . $this->quote($m[2] ?? '')
                ),
                $expression,
            );
            $assignments[] = "{$this->quote($column)} = {$expression}";
        }

        $insert = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quote($table),
            implode(', ', array_map($this->quote(...), array_keys($values))),
            implode(', ', array_fill(0, count($values), value: '?')),
        );

        $this->run(
            $mysql
                ? "{$insert} AS new ON DUPLICATE KEY UPDATE " . implode(', ', $assignments)
                : "{$insert} ON CONFLICT (" . implode(', ', array_map($this->quote(...), $keys)) . ') DO UPDATE SET ' . implode(', ', $assignments),
            array_values($values),
        );
    }

    /** Strings joined: || on SQLite and PostgreSQL, CONCAT() on MySQL (where || is OR). */
    public function concat(string ...$parts): string
    {
        return DatabaseDialect::MYSQL === $this->dialect() ? 'CONCAT(' . implode(', ', $parts) . ')' : implode(' || ', $parts);
    }

    /** A LIKE that compares as the database does ("x" LIKE ? ESCAPE '!'); escape the pattern with escapeLike(). */
    public function like(string $expression): string
    {
        return "{$expression} LIKE ? ESCAPE '!'";
    }

    /** A LIKE that ignores case on every database (PostgreSQL's LIKE does not). */
    public function likeAnyCase(string $expression): string
    {
        return "LOWER({$expression}) LIKE LOWER(?) ESCAPE '!'";
    }

    /** Text for a LIKE pattern: % and _ match themselves. '!' is the escape character, as MySQL reads a backslash in a string literal. */
    public static function escapeLike(string $text): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $text);
    }

    /** A field of a JSON column, as text (a number as its digits, JSON null as SQL NULL). */
    public function json(string $column, string $field): string
    {
        return match ($this->dialect()) {
            DatabaseDialect::SQLITE => "json_extract({$column}, '\$.{$field}')",
            DatabaseDialect::MYSQL
                => "CASE WHEN JSON_TYPE(JSON_EXTRACT({$column}, '\$.{$field}')) = 'NULL' THEN NULL ELSE JSON_UNQUOTE(JSON_EXTRACT({$column}, '\$.{$field}')) END",
            DatabaseDialect::POSTGRESQL => "({$column}::jsonb ->> '{$field}')",
        };
    }

    /** An expression as INTEGER or REAL (MySQL's names are SIGNED and DOUBLE). */
    public function cast(string $expression, string $type): string
    {
        $type = DatabaseDialect::MYSQL === $this->dialect() ? ['INTEGER' => 'SIGNED', 'REAL' => 'DOUBLE'][$type] ?? $type : $type;

        return "CAST({$expression} AS {$type})";
    }

    /** LIMIT … OFFSET …: an offset without a limit needs a limit on SQLite and MySQL. */
    public function limit(?int $limit, int $offset = 0): string
    {
        if (null !== $limit) {
            return ' LIMIT ' . max(0, $limit) . ' OFFSET ' . max(0, $offset);
        }

        if ($offset <= 0) {
            return '';
        }

        return match ($this->dialect()) {
            DatabaseDialect::SQLITE => " LIMIT -1 OFFSET {$offset}",
            DatabaseDialect::MYSQL => " LIMIT 18446744073709551615 OFFSET {$offset}",
            DatabaseDialect::POSTGRESQL => " OFFSET {$offset}",
        };
    }

    /** The values of a group joined into one string (GROUP_CONCAT, string_agg on PostgreSQL). */
    public function groupConcat(string $expression, string $separator): string
    {
        $separator = "'" . str_replace("'", replace: "''", subject: $separator) . "'";

        return match ($this->dialect()) {
            DatabaseDialect::SQLITE => "GROUP_CONCAT({$expression}, {$separator})",
            DatabaseDialect::MYSQL => "GROUP_CONCAT({$expression} SEPARATOR {$separator})",
            DatabaseDialect::POSTGRESQL => "STRING_AGG({$expression}, {$separator})",
        };
    }

    /** Whether two values are the same, NULL included (SQLite's IS). */
    public function same(string $a, string $b): string
    {
        return match ($this->dialect()) {
            DatabaseDialect::SQLITE => "{$a} IS {$b}",
            DatabaseDialect::MYSQL => "{$a} <=> {$b}",
            DatabaseDialect::POSTGRESQL => "{$a} IS NOT DISTINCT FROM {$b}",
        };
    }

    /**
     * An index on one or more columns, by name (the name must be unique in the database).
     *
     * @param list<string> $columns
     */
    // @mago-expect lint:no-boolean-flag-parameter a plain or a unique index, called with unique: true.
    public function createIndexSql(string $table, string $name, array $columns, bool $unique = false): string
    {
        return sprintf(
            'CREATE %sINDEX %s ON %s (%s)',
            $unique ? 'UNIQUE ' : '',
            $this->quote($name),
            $this->quote($table),
            implode(', ', array_map($this->quote(...), $columns)),
        );
    }

    /** Drops an index if it is there; null when there is nothing to drop (MySQL has no DROP INDEX IF EXISTS). */
    public function dropIndexSql(string $table, string $name): ?string
    {
        if (DatabaseDialect::MYSQL !== $this->dialect()) {
            return "DROP INDEX IF EXISTS {$this->quote($name)}";
        }

        $exists = null !== $this->value('SELECT 1 FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?', [$table, $name]);

        return $exists ? "DROP INDEX {$this->quote($name)} ON {$this->quote($table)}" : null;
    }

    /** @return list<string> the column names of a table, in order */
    public function columns(string $table): array
    {
        if (DatabaseDialect::SQLITE === $this->dialect()) {
            return array_values(array_map(strval(...), array_column($this->all("PRAGMA table_info({$this->quote($table)})"), 'name')));
        }

        $schema = DatabaseDialect::MYSQL === $this->dialect() ? 'DATABASE()' : 'current_schema()';

        return array_values(array_map(strval(...), array_column($this->all(
            "SELECT column_name AS name FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = ? ORDER BY ordinal_position",
            [$table],
        ), 'name')));
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $bindings = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->database->fetch(new Query($sql, $bindings));
    }

    /**
     * @param array<array-key, mixed> $bindings
     * @return array<string, mixed>|null
     */
    public function first(string $sql, array $bindings = []): ?array
    {
        /** @var array<string, mixed>|null */
        return $this->database->fetchFirst(new Query($sql, $bindings));
    }

    /** @param array<array-key, mixed> $bindings */
    public function value(string $sql, array $bindings = []): mixed
    {
        $row = $this->first($sql, $bindings);

        return null === $row ? null : array_values($row)[0] ?? null;
    }

    /** @param array<array-key, mixed> $bindings */
    public function run(string $sql, array $bindings = []): void
    {
        $this->database->execute(new Query($sql, $bindings));
    }

    /**
     * Inserts a row; the new id (0 for a table without one).
     *
     * @param array<string, mixed> $values
     */
    public function insert(string $table, array $values): int
    {
        $columns = array_keys($values);
        $sql = sprintf(
            'INSERT INTO %s (%s) VALUES (%s)',
            $this->quote($table),
            implode(', ', array_map($this->quote(...), $columns)),
            implode(', ', array_fill(0, count($columns), value: '?')),
        );

        // PostgreSQL gives the id back with RETURNING (Tempest's getLastInsertId() expects it there).
        if (DatabaseDialect::POSTGRESQL === $this->dialect()) {
            return (int) ($this->first("{$sql} RETURNING *", array_values($values))['id'] ?? 0);
        }

        $this->run($sql, array_values($values));

        return (int) $this->database->getLastInsertId()?->value;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<array-key, mixed> $bindings
     */
    public function update(string $table, array $values, string $where, array $bindings = []): void
    {
        $set = implode(', ', array_map(fn (string $c): string => "{$this->quote($c)} = ?", array_keys($values)));

        $this->run("UPDATE {$this->quote($table)} SET {$set} WHERE {$where}", [...array_values($values), ...$bindings]);
    }

    /** How deep the transactions are nested: only the outermost commits. */
    private int $depth = 0;

    /**
     * Runs the callback in a transaction on the same connection the queries
     * use. Errors roll back and are rethrown. Nested calls join the outer one.
     */
    public function transaction(callable $callback): void
    {
        if ($this->depth > 0) {
            $callback();

            return;
        }

        // SQLite: IMMEDIATE takes the write lock at once, so two writers do not deadlock later.
        $this->run(match ($this->dialect()) {
            DatabaseDialect::SQLITE => 'BEGIN IMMEDIATE',
            DatabaseDialect::MYSQL => 'START TRANSACTION',
            DatabaseDialect::POSTGRESQL => 'BEGIN',
        });
        $this->depth++;
        $committed = false;

        try {
            $callback();
            $this->depth--;
            $this->run('COMMIT');
            $committed = true;
        } finally {
            // The callback's exception goes on to the caller; a failed ROLLBACK must not hide it.
            if (! $committed) {
                $this->depth = 0;

                try {
                    $this->run('ROLLBACK');

                    // @mago-expect lint:no-empty-catch-clause rollback failure must not hide the callback's exception.
                } catch (Throwable) {
                }
            }
        }
    }

    /** The current time in UTC, as the database stores it. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds());
    }
}
