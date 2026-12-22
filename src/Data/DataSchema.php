<?php

declare(strict_types=1);

namespace Lapis\Data;

use Lapis\Database\Db;
use Tempest\Container\Singleton;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\FloatStatement;
use Tempest\Database\QueryStatements\IntegerStatement;
use Tempest\Database\QueryStatements\PrimaryKeyStatement;
use Tempest\Database\QueryStatements\TextStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

use function array_column;
use function array_diff_key;
use function array_fill;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_push;
use function array_values;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function str_replace;

/**
 * Keeps the SQL tables in step with the data/*.php definitions.
 * Additive changes (new table, new column, new index) are applied on their
 * own; destructive ones (dropping a column or a table) only with
 * `./lapis data:migrate --force`. Applied schemas are kept in data_tables.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods compares the data/*.php definitions with the database and applies the difference; the plan and its steps belong together.
final readonly class DataSchema
{
    /** The database and the data tables. */
    public function __construct(
        private Db $db,
        private DataRegistry $registry,
    ) {}

    /**
     * Cheap check for every boot: only looks deeper when a definition file
     * changed. The fingerprint is kept in the database itself, so a new or
     * restored database is checked too.
     */
    public function autoMigrate(): void
    {
        $fingerprint = $this->registry->fingerprint();

        $unchanged = $this->db->value("SELECT value FROM lapis_meta WHERE \"key\" = 'data_fingerprint'") === $fingerprint;

        if ($unchanged) {
            return;
        }

        $this->apply(destructive: false);
        $this->db->upsert('lapis_meta', ['key' => 'data_fingerprint', 'value' => $fingerprint], ['key'], ['value']);
    }

    /** @return list<array{table: string, change: string, column?: string, destructive: bool, sql: list<string>}> */
    // @mago-expect lint:halstead walks every table and column once, comparing definition and database side by side.
    public function plan(): array
    {
        $changes = [];
        $stored = $this->stored();

        foreach ($this->registry->all() as $name => $table) {
            $sql = $table->sqlName();
            $exists = $this->db->tableExists($sql);

            // Document collections share one table; their fields need no migration.
            if ($table->documents) {
                if (! $exists && ! in_array('documents', array_column($changes, 'change'), strict: true)) {
                    $changes[] = $this->documentsTableChange($name);
                }

                continue;
            }

            if (! $exists) {
                $changes[] = ['table' => $name, 'change' => 'create', 'destructive' => false, 'sql' => $this->createSql($table)];

                continue;
            }

            $before = $stored[$name] ?? $this->introspect($sql);
            $after = $table->schema();

            foreach ($after as $column => $definition) {
                if (! array_key_exists($column, $before)) {
                    $changes[] = [
                        'table' => $name,
                        'change' => 'add',
                        'column' => $column,
                        'destructive' => false,
                        'sql' => [
                            $this->compile(new AlterTableStatement($sql)->add(self::columnStatement($column, $table->column($column), $definition))),
                            ...$this->indexSql($sql, $column, $definition),
                        ],
                    ];

                    continue;
                }

                if ($before[$column]['unique'] !== $definition['unique'] || $before[$column]['index'] !== $definition['index']) {
                    $changes[] = [
                        'table' => $name,
                        'change' => 'index',
                        'column' => $column,
                        'destructive' => false,
                        'sql' => [
                            ...$this->dropIndexesSql($sql, $column),
                            ...$this->indexSql($sql, $column, $definition),
                        ],
                    ];
                }
            }

            foreach (array_diff_key($before, $after) as $column => $_) {
                $changes[] = [
                    'table' => $name,
                    'change' => 'drop column',
                    'column' => $column,
                    'destructive' => true,
                    'sql' => [
                        ...$this->dropIndexesSql($sql, $column),
                        "ALTER TABLE {$this->db->quote($sql)} DROP COLUMN {$this->db->quote($column)}",
                    ],
                ];
            }
        }

        return [...$changes, ...$this->planRemovedTables($stored)];
    }

    /** @return array{table: string, change: string, destructive: bool, sql: list<string>} */
    private function documentsTableChange(string $name): array
    {
        return [
            'table' => $name,
            'change' => 'documents',
            'destructive' => false,
            'sql' => [
                $this->compile(new CreateTableStatement('data_documents', [
                    new PrimaryKeyStatement(),
                    new VarcharStatement('collection'),
                    new TextStatement('data'),
                    new IntegerStatement('sort', default: 0),
                    new TextStatement('created_at'),
                    new TextStatement('updated_at'),
                ])),
                $this->db->createIndexSql('data_documents', 'data_documents_collection', ['collection', 'sort']),
            ],
        ];
    }

    /**
     * @param array<string, array<string, array{type: string, unique: bool, index: bool}>> $stored
     * @return list<array{table: string, change: string, destructive: bool, sql: list<string>}>
     */
    private function planRemovedTables(array $stored): array
    {
        $changes = [];

        foreach (array_diff_key($stored, $this->registry->all()) as $name => $schema) {
            if (array_key_exists('__documents', $schema)) {
                $changes[] = [
                    'table' => $name,
                    'change' => 'drop collection',
                    'destructive' => true,
                    'sql' => [
                        'DELETE FROM '
                            . $this->db->quote('data_documents')
                            . ' WHERE '
                            . $this->db->quote('collection')
                            . " = '"
                            . str_replace("'", replace: "''", subject: $name)
                            . "'",
                    ],
                ];

                continue;
            }

            $sql = 'data_' . str_replace('-', replace: '_', subject: $name);
            $changes[] = ['table' => $name, 'change' => 'drop table', 'destructive' => true, 'sql' => ["DROP TABLE IF EXISTS {$this->db->quote($sql)}"]];
        }

        return $changes;
    }

    /** @return list<array{table: string, change: string, column?: string, destructive: bool, sql: list<string>}> the changes that were applied */
    public function apply(bool $destructive): array
    {
        $applied = [];
        $changes = array_values(array_filter(
            $this->plan(),
            /** @param array{destructive: bool, ...} $c */
            static fn (array $c): bool => $destructive || ! $c['destructive'],
        ));

        if ([] === $changes) {
            $this->remember(withDropped: $destructive);

            return [];
        }

        $this->db->transaction(function () use ($changes, &$applied): void {
            foreach ($changes as $change) {
                foreach ($change['sql'] as $statement) {
                    $this->db->run($statement);
                }

                $applied[] = $change;
            }
        });

        $this->remember(withDropped: $destructive);

        return $applied;
    }

    /** @return list<string> the table, its sort index and the columns' indexes */
    private function createSql(Table $table): array
    {
        $sql = $table->sqlName();
        $columns = [new PrimaryKeyStatement(), new IntegerStatement('sort', default: 0), new TextStatement('created_at'), new TextStatement('updated_at')];

        foreach ($table->schema() as $name => $definition) {
            $columns[] = self::columnStatement($name, $table->column($name), $definition);
        }

        $statements = [$this->compile(new CreateTableStatement($sql, $columns)), $this->db->createIndexSql($sql, "{$sql}_sort_index", ['sort'])];

        foreach ($table->schema() as $name => $definition) {
            array_push($statements, ...$this->indexSql($sql, $name, $definition));
        }

        return $statements;
    }

    /**
     * A data column as Tempest compiles it for this database. A toggle is
     * NOT NULL with its default; text that is indexed is a VARCHAR(500)
     * (MySQL indexes no TEXT; a Text column takes 500 characters by default).
     *
     * @param array{type: string, unique: bool, index: bool} $definition
     */
    private static function columnStatement(string $name, ?Column $column, array $definition): QueryStatement
    {
        return match (true) {
            'toggle' === $column?->type => new IntegerStatement($name, default: (int) $column->default),
            'INTEGER' === $definition['type'] => new IntegerStatement($name, nullable: true),
            'REAL' === $definition['type'] => new FloatStatement($name, nullable: true),
            $definition['unique'] || $definition['index'] => new VarcharStatement($name, size: 500, nullable: true),
            default => new TextStatement($name, nullable: true),
        };
    }

    /**
     * @param array{type: string, unique: bool, index: bool} $definition
     *
     * @return list<string>
     */
    private function indexSql(string $table, string $column, array $definition): array
    {
        return match (true) {
            $definition['unique'] => [$this->db->createIndexSql($table, "{$table}_{$column}_unique", [$column], unique: true)],
            $definition['index'] => [$this->db->createIndexSql($table, "{$table}_{$column}_index", [$column])],
            default => [],
        };
    }

    /** @return list<string> drops a column's unique and plain index, where they exist */
    private function dropIndexesSql(string $table, string $column): array
    {
        return array_values(array_filter([
            $this->db->dropIndexSql($table, "{$table}_{$column}_unique"),
            $this->db->dropIndexSql($table, "{$table}_{$column}_index"),
        ]));
    }

    /** A statement as SQL of the database's dialect. */
    private function compile(QueryStatement $statement): string
    {
        return $statement->compile($this->db->dialect());
    }

    /**
     * Schema of a table Lapis has no record of (made by hand): its columns, without their indexes.
     *
     * @return array<string, array{type: string, unique: bool, index: bool}>
     */
    private function introspect(string $sql): array
    {
        $columns = [];

        foreach ($this->db->columns($sql) as $name) {
            if (in_array($name, ['id', 'sort', 'created_at', 'updated_at'], strict: true)) {
                continue;
            }

            $columns[$name] = ['type' => '', 'unique' => false, 'index' => false];
        }

        return $columns;
    }

    /**
     * What each table looked like when Lapis last brought it in step.
     *
     * @return array<string, array<string, array{type: string, unique: bool, index: bool}>>
     */
    private function stored(): array
    {
        $stored = [];

        /** @var list<array{name: string, schema: string}> $rows */
        $rows = $this->db->all('SELECT name, "schema" FROM data_tables');

        foreach ($rows as $row) {
            $stored[$row['name']] = self::definitions(json_decode($row['schema'], associative: true));
        }

        return $stored;
    }

    /**
     * A stored schema, checked: column => its type and indexes.
     *
     * @return array<string, array{type: string, unique: bool, index: bool}>
     */
    private static function definitions(mixed $schema): array
    {
        $definitions = [];

        /** @var mixed $definition */
        foreach (is_array($schema) ? $schema : [] as $column => $definition) {
            $definitions[(string) $column] = [
                'type' => is_array($definition) && is_string($definition['type'] ?? null) ? $definition['type'] : '',
                'unique' => is_array($definition) && true === ($definition['unique'] ?? false),
                'index' => is_array($definition) && true === ($definition['index'] ?? false),
            ];
        }

        return $definitions;
    }

    /** Stores what the tables look like now. Without $withDropped, dropped-but-pending columns stay known. */
    // @mago-expect lint:no-boolean-flag-parameter the --force flag of data:migrate, handed on.
    private function remember(bool $withDropped): void
    {
        foreach ($this->registry->all() as $name => $table) {
            $schema = $table->schema();

            if (! $withDropped && ! $table->documents) {
                // Columns still in the SQL table (not dropped yet) stay part of the stored schema.
                foreach ($this->introspect($table->sqlName()) as $column => $definition) {
                    $schema[$column] ??= $definition;
                }
            }

            $this->db->upsert('data_tables', ['name' => $name, 'schema' => json_encode($schema), 'updated_at' => Db::now()], ['name'], ['schema', 'updated_at']);
        }

        if ($withDropped) {
            $names = array_keys($this->registry->all());
            $this->db->run('DELETE FROM data_tables' . ($names ? ' WHERE name NOT IN (' . implode(',', array_fill(0, count($names), value: '?')) . ')' : ''), $names);
        }
    }
}
