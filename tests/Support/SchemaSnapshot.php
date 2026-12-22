<?php

declare(strict_types=1);

namespace Lapis\Tests\Support;

use Lapis\Database\Db;
use Tempest\Database\Config\DatabaseDialect;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function explode;
use function implode;
use function str_contains;
use function str_starts_with;
use function strcmp;
use function stripos;
use function strtolower;
use function strtoupper;
use function usort;

/**
 * What a database says about Lapis's tables (SchemaTest's snapshots) and a
 * column's type in SQLite's affinity terms, whichever database named it.
 */
final class SchemaSnapshot
{
    /** Lapis's tables, in the order the snapshot lists them. */
    public const array TABLES = [
        'audit_log',
        'blocks',
        'custom_forms',
        'data_tables',
        'editor_presence',
        'form_submissions',
        'lapis_meta',
        'lapis_outbox',
        'login_attempts',
        'mcp_auth_codes',
        'mcp_clients',
        'mcp_tokens',
        'not_found',
        'pages',
        'password_resets',
        'rate_limits',
        'redirects',
        'review_requests',
        'revisions',
        'schedules',
        'settings',
        'setting_translations',
        'uploads',
        'user_factors',
        'user_recovery_codes',
        'users',
    ];

    /** The columns and indexes of each table, as the database reports them. */
    public static function of(Db $db): array
    {
        $schema = [];

        foreach (self::TABLES as $table) {
            $one = DatabaseDialect::SQLITE === $db->dialect() ? self::sqliteTableSchema($db, $table) : self::serverTableSchema($db, $table);
            usort($one['columns'], static fn (array $a, array $b) => strcmp($a['name'], $b['name']));
            usort($one['indexes'], static fn (array $a, array $b) => strcmp(implode(',', $a['columns']), implode(',', $b['columns'])));
            $schema[$table] = $one;
        }

        return $schema;
    }

    /** @return array{columns: list<array<string, mixed>>, autoincrement: bool, indexes: list<array{columns: list<string>, unique: bool}>} */
    public static function sqliteTableSchema(Db $db, string $table): array
    {
        $sql = (string) $db->value("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?", [$table]);
        $columns = array_map(static fn (array $c) => [
            'name' => $c['name'],
            'type' => self::columnAffinity((string) $c['type']),
            'notnull' => (bool) $c['notnull'],
            'default' => $c['dflt_value'],
            'pk' => (int) $c['pk'],
        ], $db->all("PRAGMA table_info(\"{$table}\")"));
        $indexes = array_map(
            static fn (array $i) => [
                'columns' => array_column($db->all("PRAGMA index_info(\"{$i['name']}\")"), 'name'),
                'unique' => (bool) $i['unique'],
            ],
            array_filter($db->all("PRAGMA index_list(\"{$table}\")"), static fn (array $i) => 'pk' !== $i['origin']),
        );

        return ['columns' => $columns, 'autoincrement' => false !== stripos($sql, needle: 'AUTOINCREMENT'), 'indexes' => array_values($indexes)];
    }

    /** MySQL and PostgreSQL: information_schema, and the indexes from each one's own catalog. */
    public static function serverTableSchema(Db $db, string $table): array
    {
        $mysql = DatabaseDialect::MYSQL === $db->dialect();
        $schema = $mysql ? 'DATABASE()' : 'current_schema()';
        $keys = array_column(
            $db->all(
                "SELECT k.column_name AS name, k.ordinal_position AS position FROM information_schema.table_constraints c
             JOIN information_schema.key_column_usage k ON k.constraint_name = c.constraint_name AND k.table_schema = c.table_schema AND k.table_name = c.table_name
             WHERE c.constraint_type = 'PRIMARY KEY' AND c.table_schema = {$schema} AND c.table_name = ?",
                [$table],
            ),
            'position',
            'name',
        );
        $rows = $db->all(
            $mysql
                ? 'SELECT column_name AS name, column_type AS type, is_nullable AS nullable, column_default AS dflt, extra AS extra FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?'
                : "SELECT column_name AS name, data_type || COALESCE('(' || character_maximum_length || ')', '') AS type, is_nullable AS nullable, column_default AS dflt, '' AS extra FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?",
            [$table],
        );

        $autoincrement = false;
        $columns = array_map(static function (array $c) use ($keys, &$autoincrement): array {
            $counts = str_contains((string) $c['extra'], 'auto_increment') || str_starts_with((string) $c['dflt'], 'nextval(');
            $autoincrement = $autoincrement || $counts;

            return [
                'name' => $c['name'],
                'type' => strtolower((string) $c['type']),
                'notnull' => 'NO' === $c['nullable'],
                'default' => $counts ? null : $c['dflt'],
                'pk' => (int) ($keys[$c['name']] ?? 0),
            ];
        }, $rows);

        $indexes = $mysql
            ? $db->all(
                "SELECT index_name AS name, MIN(non_unique) = 0 AS is_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index SEPARATOR ',') AS columns FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = ? AND index_name <> 'PRIMARY' GROUP BY index_name",
                [$table],
            )
            : $db->all(
                "SELECT i.relname AS name, ix.indisunique AS is_unique, STRING_AGG(a.attname, ',' ORDER BY k.ord) AS columns FROM pg_index ix
                 JOIN pg_class t ON t.oid = ix.indrelid JOIN pg_class i ON i.oid = ix.indexrelid JOIN pg_namespace n ON n.oid = t.relnamespace
                 JOIN LATERAL unnest(ix.indkey) WITH ORDINALITY AS k(attnum, ord) ON true
                 JOIN pg_attribute a ON a.attrelid = t.oid AND a.attnum = k.attnum
                 WHERE n.nspname = current_schema() AND t.relname = ? AND NOT ix.indisprimary GROUP BY i.relname, ix.indisunique",
                [$table],
            );

        return [
            'columns' => $columns,
            'autoincrement' => $autoincrement,
            'indexes' => array_map(static fn (array $i) => ['columns' => explode(',', (string) $i['columns']), 'unique' => (bool) $i['is_unique']], $indexes),
        ];
    }

    /**
     * A column type as INTEGER, TEXT, REAL or NUMERIC, whichever database named it
     * (SQLite's affinity rules: VARCHAR is TEXT, BIGINT is INTEGER, DOUBLE is REAL).
     */
    public static function columnAffinity(string $type): string
    {
        $type = strtoupper($type);

        return match (true) {
            str_contains($type, 'INT') => 'INTEGER',
            str_contains($type, 'CHAR'), str_contains($type, 'CLOB'), str_contains($type, 'TEXT') => 'TEXT',
            str_contains($type, 'REAL'), str_contains($type, 'FLOA'), str_contains($type, 'DOUB') => 'REAL',
            default => 'NUMERIC',
        };
    }

    /** @return array<string, string> a table's columns, name => columnAffinity() of its type */
    public static function columnTypes(Db $db, string $table): array
    {
        if (DatabaseDialect::SQLITE === $db->dialect()) {
            return array_map(self::columnAffinity(...), array_column($db->all("PRAGMA table_info(\"{$table}\")"), 'type', 'name'));
        }

        $schema = DatabaseDialect::MYSQL === $db->dialect() ? 'DATABASE()' : 'current_schema()';

        return array_map(
            self::columnAffinity(...),
            array_column(
                $db->all("SELECT column_name AS name, data_type AS type FROM information_schema.columns WHERE table_schema = {$schema} AND table_name = ?", [$table]),
                'type',
                'name',
            ),
        );
    }
}
