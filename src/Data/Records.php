<?php

declare(strict_types=1);

namespace Lapis\Data;

use InvalidArgumentException;
use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\Events\DataChanged;
use Lapis\Events\DataSaving;
use Lapis\Http\PageCacheRules;
use Lapis\Validation\ValueType;
use Tempest\Support\Paginator\PaginatedData;
use Tempest\Support\Paginator\Paginator;

use function array_column;
use function array_diff;
use function array_fill;
use function array_filter;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_push;
use function array_reverse;
use function array_unique;
use function array_values;
use function count;
use function fgetcsv;
use function fopen;
use function fputcsv;
use function func_num_args;
use function fwrite;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function preg_match;
use function preg_replace;
use function rewind;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strpos;
use function strtolower;
use function strtoupper;
use function substr;
use function substr_count;
use function Tempest\Container\get;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Records of a data table. Queries are immutable (every call returns a copy)
 * and accept only declared columns, so they are safe with user input:
 *
 *   $cms->data('products')->where('available', true)->where('price', '<', 200)->orderBy('price')->limit(10)->get()
 *   $cms->data('products')->findBy('slug', $params['slug'])
 *   $cms->data('products')->search($cms->query('q'))->paginate(page: 2, perPage: 12)
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the query builder and validator of one data table, the API of $cms->data().
final class Records
{
    /** The comparisons where() accepts. */
    private const array OPERATORS = ['=', '!=', '<', '>', '<=', '>=', 'like'];

    /** @var list<array{0: string, 1: list<mixed>}> */
    private array $where = [];

    /** @var list<string> */
    private array $order = [];

    /** At most this many rows, null for all. */
    private ?int $limit = null;
    /** Rows skipped before the first. */
    private int $offset = 0;

    /** @var array<string, Column> key => reference column whose records get() loads */
    private array $with = [];

    /** The table definition and its database. */
    public function __construct(
        public readonly Table $table,
        private readonly Db $db,
    ) {}

    /** @throws InvalidArgumentException an unknown column or operator */
    public function where(string $column, mixed $operatorOrValue, mixed $value = null): self
    {
        /** @var mixed $value */
        [$operator, $value] = func_num_args() === 2 ? ['=', $operatorOrValue] : [strtolower(is_string($operatorOrValue) ? $operatorOrValue : ''), $value];

        if (! in_array($operator, self::OPERATORS, strict: true)) {
            throw new InvalidArgumentException("Unknown operator: {$operator}");
        }

        $copy = clone $this;

        $copy->where[] = null === $value
            ? [$this->column($column) . ('!=' === $operator ? ' IS NOT NULL' : ' IS NULL'), []]
            : [$this->column($column) . ' ' . strtoupper($operator) . ' ?', [is_bool($value) ? (int) $value : $value]];

        return $copy;
    }

    /**
     * @param list<mixed> $values
     *
     * @throws InvalidArgumentException an unknown column
     */
    public function whereIn(string $column, array $values): self
    {
        $copy = clone $this;
        $bindings = array_map(static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v, array_values($values));
        $copy->where[] = [] === $bindings
            ? ['0 = 1', []]
            : [$this->column($column) . ' IN (' . implode(',', array_fill(0, count($bindings), value: '?')) . ')', $bindings];

        return $copy;
    }

    /** Text search in the text-like columns. */
    public function search(?string $text): self
    {
        $text = trim((string) $text);

        if ('' === $text) {
            return $this;
        }

        $columns = array_keys(array_filter($this->table->columns, static fn (Column $column): bool => $column->isSearchable()));

        if ([] === $columns) {
            return $this;
        }

        $like = '%' . Db::escapeLike($text) . '%';
        $copy = clone $this;
        // Case does not count, on any database (PostgreSQL's LIKE is case-sensitive).
        $copy->where[] = [
            '(' . implode(' OR ', array_map(fn (string $c): string => $this->db->likeAnyCase($this->expression($c)), $columns)) . ')',
            array_fill(0, count($columns), $like),
        ];

        return $copy;
    }

    /**
     * Filters by declared filterable columns (select, multiselect, tags, toggle, date, reference).
     * Unknown, non-filterable, non-array or empty inputs are ignored, so
     * `$cms->query('filter')` can be passed straight in.
     */
    public function filter(mixed $filters): self
    {
        if (! is_array($filters) || [] === $filters) {
            return $this;
        }

        $copy = clone $this;

        /** @var mixed $value */
        foreach ($filters as $name => $value) {
            if (! is_string($name)) {
                continue;
            }

            $column = $this->table->column($name);

            if (null === $column || ! $column->isFilterable()) {
                continue;
            }

            foreach ($this->filterConditions($column, $value) as $condition) {
                $copy->where[] = $condition;
            }
        }

        return $copy;
    }

    /**
     * Loads the records reference columns point at, one query per column (no N+1):
     * ->with('category_id') puts the category under 'category' (the name without
     * _id), or under 'category_id_record' when the name has no _id or the shorter
     * name is a column; ->with(['cat' => 'category_id']) names the key. A missing
     * record is null.
     *
     * @param string|array<array-key, string> ...$columns
     *
     * @throws InvalidArgumentException not a reference column
     */
    public function with(string|array ...$columns): self
    {
        $copy = clone $this;

        foreach ($columns as $column) {
            foreach (is_array($column) ? $column : [$column] as $key => $name) {
                $reference = $this->table->column($name);

                if ('reference' !== $reference?->type) {
                    throw new InvalidArgumentException("{$name} is not a reference column of data table {$this->table->name}");
                }

                $copy->with[is_string($key) ? $key : $this->relationKey($name)] = $reference;
            }
        }

        return $copy;
    }

    /** @throws InvalidArgumentException an unknown column */
    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $copy = clone $this;
        $copy->order[] = $this->column($column) . (strtolower($direction) === 'desc' ? ' DESC' : ' ASC');

        return $copy;
    }

    /** At most $limit rows. */
    public function limit(int $limit): self
    {
        $copy = clone $this;
        $copy->limit = max(0, $limit);

        return $copy;
    }

    /** Skips the first $offset rows. */
    public function offset(int $offset): self
    {
        $copy = clone $this;
        $copy->offset = max(0, $offset);

        return $copy;
    }

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        get(PageCacheRules::class)->tag("data:{$this->table->name}");
        [$where, $bindings] = $this->whereSql();
        $order = [] === $this->order ? [$this->table->sortable ? '"sort" ASC, "id" ASC' : '"id" DESC'] : $this->order;
        $sql = "SELECT * FROM {$this->from()}{$where} ORDER BY " . implode(', ', $order) . $this->db->limit($this->limit, $this->offset);

        $rows = array_map($this->hydrate(...), $this->db->all($sql, $bindings));

        foreach ($this->with as $key => $column) {
            $related = $this->related($column, array_column($rows, $column->name));

            foreach ($rows as $i => $row) {
                /** @var mixed $id */
                $id = $row[$column->name] ?? null;
                $rows[$i][$key] = is_int($id) ? $related[$id] ?? null : null;
            }
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        return $this->limit(1)->get()[0] ?? null;
    }

    /** How many rows match. */
    public function count(): int
    {
        get(PageCacheRules::class)->tag("data:{$this->table->name}");
        [$where, $bindings] = $this->whereSql();

        return (int) $this->db->value("SELECT COUNT(*) FROM {$this->from()}{$where}", $bindings);
    }

    /**
     * A page of the records: Tempest's PaginatedData ($result->data, currentPage,
     * totalPages, totalItems, hasNext, nextPage, pageRange…). A page past the
     * last one gives the last one.
     *
     * @return PaginatedData<array<string, mixed>>
     */
    public function paginate(int $page = 1, int $perPage = 20): PaginatedData
    {
        return new Paginator(totalItems: $this->count(), itemsPerPage: max(1, $perPage), currentPage: max(1, $page))
            ->paginateWith(
                /** @return list<array<string, mixed>> */
                fn (int $limit, int $offset): array => $this->limit($limit)->offset($offset)->get(),
            );
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $copy = clone $this;
        $copy->where[] = ['"id" = ?', [$id]];

        return $copy->first();
    }

    /**
     * @return array<string, mixed>|null
     *
     * @throws InvalidArgumentException an unknown column
     */
    public function findBy(string $column, mixed $value): ?array
    {
        return $this->where($column, $value)->first();
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{0: array<string, mixed>, 1: array<string, string>} [clean values, errors by column]
     */
    // @mago-expect lint:halstead one pass over the columns: clean, slug, uniqueness, errors; the cases read best together.
    public function validate(array $input, ?int $id = null): array
    {
        $values = [];
        $errors = [];

        foreach ($this->table->columns as $name => $column) {
            if (! array_key_exists($name, $input) && null !== $id) {
                continue; // partial update
            }

            /** @var mixed $value */
            [$value, $error] = $column->clean($input[$name] ?? (null === $id ? $column->default : null));

            if ('slug' === $column->type && (null === $value || '' === $value) && null !== $column->from) {
                /** @var mixed $source */
                $source = $input[$column->from] ?? $this->find((int) $id)[$column->from] ?? '';
                $slug = PageRepository::slugify(is_scalar($source) ? (string) $source : '');
                $value = '' === $slug ? null : $slug;
            }

            if (null !== $error) {
                $errors[$name] = $error;

                continue;
            }

            $missing = 'reference' === $column->type && is_int($value) && null === $this->target($column)?->find($value);

            if ($missing) {
                $errors[$name] = translate('lapis.data.no_such_referenced_record');

                continue;
            }

            $unique = $column->unique && null !== $value;

            if ($unique && 'slug' === $column->type) {
                $value = $this->uniqueSlug(is_scalar($value) ? (string) $value : '', $name, $id);
            }

            $taken = $unique && 'slug' !== $column->type && $this->taken($name, $value, $id);

            if ($taken) {
                $errors[$name] = translate('lapis.data.value_already_taken');

                continue;
            }

            $values[$name] = $value;
        }

        return [$values, $errors];
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, mixed> the stored record
     *
     * @throws DataValidationFailed
     */
    public function create(array $input): array
    {
        [$values, $errors] = $this->validate($input);

        if ([] !== $errors) {
            throw new DataValidationFailed($errors);
        }

        $this->saving('created', $values);

        $now = Db::now();
        [$scope, $scopeBindings] = $this->scope();
        $sort = $this->table->sortable
            ? (int) $this->db->value("SELECT COALESCE(MAX(sort), 0) + 10 FROM {$this->from()}" . (null === $scope ? '' : " WHERE {$scope}"), $scopeBindings)
            : 0;
        $columns = $this->table->documents
            ? ['collection' => $this->table->name, 'data' => json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
            : $this->toSqlValues($values);
        $id = $this->db->insert($this->table->sqlName(), [...$columns, 'sort' => $sort, 'created_at' => $now, 'updated_at' => $now]);
        $stored = $this->stored($id);
        event(new DataChanged($this->table->name, $id, 'created', after: $stored));

        return $stored;
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array<string, mixed> the stored record
     *
     * @throws DataValidationFailed
     */
    public function update(int $id, array $input): array
    {
        $existing = $this->find($id);

        if (null === $existing) {
            throw new DataValidationFailed(['id' => translate('lapis.data.no_such_record')]);
        }

        [$values, $errors] = $this->validate($input, $id);

        if ([] !== $errors) {
            throw new DataValidationFailed($errors);
        }

        $this->saving('updated', $values, $existing);

        $columns = $this->table->documents
            ? ['data' => json_encode(self::forStorage([...array_intersect_key($existing, $this->table->columns), ...$values]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]
            : $this->toSqlValues($values);
        $this->db->update($this->table->sqlName(), [...$columns, 'updated_at' => Db::now()], 'id = ?', [$id]);
        $stored = $this->stored($id);
        event(new DataChanged($this->table->name, $id, 'updated', $existing, $stored));

        return $stored;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $before
     *
     * @throws DataValidationFailed a listener called fail()
     */
    private function saving(string $action, array $values, ?array $before = null): void
    {
        $event = new DataSaving($this->table->name, $action, $values, $before);
        event($event);

        if ([] !== $event->failures) {
            throw new DataValidationFailed($event->failures);
        }
    }

    /**
     * A record just written: deleted in between, it fails like a missing one.
     *
     * @return array<string, mixed>
     *
     * @throws DataValidationFailed
     */
    private function stored(int $id): array
    {
        return $this->find($id) ?? throw new DataValidationFailed(['id' => translate('lapis.data.no_such_record')]);
    }

    /** Deletes a row (in a document collection, only one of this collection). */
    public function delete(int $id): void
    {
        $before = $this->find($id);
        [$scope, $bindings] = $this->scope();
        $this->db->run("DELETE FROM {$this->from()} WHERE id = ?" . (null === $scope ? '' : " AND {$scope}"), [$id, ...$bindings]);
        event(new DataChanged($this->table->name, $id, 'deleted', $before));
    }

    /**
     * The table as CSV for spreadsheets (UTF-8 with BOM, semicolons like the
     * submissions export): one column per field, named as in the definition so
     * the file imports again (importCsv()). Text starting like a formula is
     * neutralized with a leading apostrophe, which importCsv() takes off.
     */
    public function exportCsv(): string
    {
        $out = fopen('php://temp', mode: 'r+');
        fwrite($out, data: "\xEF\xBB\xBF");
        fputcsv($out, array_keys($this->table->columns), separator: ';', enclosure: '"', escape: '');

        // shortcut: all rows in memory, fine for editor-sized tables; stream in pages for huge ones.
        foreach ($this->table->sortable ? $this->get() : array_reverse($this->get()) as $row) {
            fputcsv(
                $out,
                array_map(static fn (string $name): string => self::csvCell($row[$name] ?? null), array_keys($this->table->columns)),
                separator: ';',
                enclosure: '"',
                escape: '',
            );
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * Adds the rows of a CSV (UTF-8, with or without BOM, `;` or `,`) whose
     * first row names the columns; unknown columns are ignored. All or nothing:
     * when any row is invalid (or $dryRun) nothing is stored. Row numbers are
     * the spreadsheet's (the header is row 1).
     *
     * @return array{imported: int, errors: list<array{row: int, errors: array<string, string>}>, ignored: list<string>} imported: rows stored (or that would be, for $dryRun)
     *
     * @throws InvalidArgumentException no column of the table in the header
     */
    // @mago-expect lint:no-boolean-flag-parameter,halstead a dry-run flag, like the console option; one pass over the CSV: header, rows, validation and rollback.
    public function importCsv(string $csv, bool $dryRun = false): array
    {
        $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, offset: 3) : $csv;
        $lineEnd = strpos($csv, needle: "\n");
        $firstLine = false === $lineEnd ? $csv : substr($csv, offset: 0, length: $lineEnd);
        $separator = substr_count($firstLine, needle: ';') > substr_count($firstLine, needle: ',') ? ';' : ',';

        $in = fopen('php://temp', mode: 'r+');
        fwrite($in, data: $csv);
        rewind($in);

        $header = array_map(static fn (?string $name): string => trim((string) $name), self::csvLine($in, $separator));
        $known = array_filter($header, fn (string $name): bool => array_key_exists($name, $this->table->columns));

        if ([] === $known) {
            throw new InvalidArgumentException(translate('lapis.data.csv_no_known_columns'));
        }

        $ignored = array_values(array_filter(array_diff($header, $known), static fn (string $name): bool => '' !== $name));
        $imported = 0;
        $errors = [];

        try {
            $this->db->transaction(
                /** @throws DataValidationFailed */ function () use ($in, $separator, $known, $dryRun, &$imported, &$errors): void {
                    for ($row = 2;; $row++) {
                        $cells = self::csvLine($in, $separator);

                        if ([] === $cells) {
                            break; // the end
                        }

                        if ([null] === $cells) {
                            continue; // a blank line
                        }

                        $input = [];

                        foreach ($known as $i => $name) {
                            // Undo the formula guard of exportCsv().
                            $input[$name] = preg_replace("/^'(?=[=+\\-@\t\r])/", replacement: '', subject: $cells[$i] ?? '');
                        }

                        try {
                            $this->create($input);
                            $imported++;
                        } catch (DataValidationFailed $failure) {
                            $errors[] = ['row' => $row, 'errors' => $failure->errors];
                        }
                    }

                    // Rolls the rows back: nothing is stored unless every row is.
                    if ([] !== $errors || $dryRun) {
                        throw new DataValidationFailed([]);
                    }
                },
            );
        } catch (DataValidationFailed) {
            $imported = [] === $errors ? $imported : 0;
        }

        return ['imported' => $imported, 'errors' => $errors, 'ignored' => $ignored];
    }

    /**
     * A value as a spreadsheet cell: no formulas (a leading apostrophe), but
     * numbers such as -5 stay as they are.
     *
     * @pure
     */
    private static function csvCell(mixed $value): string
    {
        $text = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_array($value) => self::csvList($value),
            is_scalar($value) => (string) $value,
            default => '',
        };

        $formula = 1 === preg_match('/^[=+\-@\t\r]/', $text);
        $number = is_numeric($text);

        return $formula && ! $number ? "'{$text}" : $text;
    }

    /**
     * Serializes a list column for CSV: comma-separated when plain, JSON when an item contains a comma or starts with [.
     *
     * @param array<array-key, mixed> $values
     *
     * @pure
     */
    private static function csvList(array $values): string
    {
        $items = array_values(array_filter($values, is_string(...)));

        if ([] === $items) {
            return '';
        }

        foreach ($items as $item) {
            if (str_contains($item, ',') || str_starts_with($item, '[')) {
                return (string) json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
        }

        return implode(', ', $items);
    }

    /**
     * The next line of a CSV; [] at the end.
     *
     * @param resource $in
     * @return list<?string>
     */
    private static function csvLine(mixed $in, string $separator): array
    {
        $line = fgetcsv($in, separator: $separator, enclosure: '"', escape: '');

        return false === $line ? [] : array_values(array_map(static fn (mixed $cell): ?string => is_string($cell) ? $cell : null, $line));
    }

    /** @param list<int> $ids */
    public function reorder(array $ids): void
    {
        $this->db->transaction(function () use ($ids): void {
            foreach (array_values($ids) as $i => $id) {
                [$scope, $bindings] = $this->scope();
                $this->db->run("UPDATE {$this->from()} SET sort = ? WHERE id = ?" . (null === $scope ? '' : " AND {$scope}"), [($i + 1) * 10, $id, ...$bindings]);
            }
        });

        event(new DataChanged($this->table->name, null, 'reordered'));
    }

    /** @throws InvalidArgumentException an unknown column */
    private function column(string $name): string
    {
        if (! $this->table->hasColumn($name)) {
            throw new InvalidArgumentException("Unknown column {$name} in data table {$this->table->name}");
        }

        return $this->expression($name);
    }

    /** The records of the table a reference column points at, null when there is no such table. */
    private function target(Column $column): ?self
    {
        $table = get(DataRegistry::class)->get((string) $column->table);

        return null === $table ? null : new self($table, $this->db);
    }

    /**
     * The records a reference column's values point at, in one query.
     *
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed> id => record
     */
    private function related(Column $column, array $values): array
    {
        $ids = [...array_unique(array_filter($values, is_int(...)))];
        $target = $this->target($column);

        if (null === $target || [] === $ids) {
            return [];
        }

        $target->where[] = ['"id" IN (' . implode(',', array_fill(0, count($ids), value: '?')) . ')', $ids];

        return array_column($target->get(), null, 'id');
    }

    /**
     * The key ->with() puts a reference column's record under: category_id → category, else author → author_record.
     *
     * @mutation-free
     */
    private function relationKey(string $column): string
    {
        $short = str_ends_with($column, '_id') ? substr($column, offset: 0, length: -3) : '';

        return '' !== $short && ! $this->table->hasColumn($short) ? $short : "{$column}_record";
    }

    /** The SQL of a column that is there (checked by column(), or one of the table's own). */
    private function expression(string $name): string
    {
        // A document collection's fields live in its JSON.
        $declared = $this->table->columns[$name] ?? null;

        if (! $this->table->documents || null === $declared) {
            return "\"{$name}\"";
        }

        // The cast gives the expression the column's affinity, so bound strings compare as numbers.
        $field = $this->db->json('"data"', $name);
        $type = $declared->sqlType();

        return 'TEXT' === $type ? $field : $this->db->cast($field, $type);
    }

    /**
     * The table's quoted SQL name.
     *
     * @mutation-free
     */
    private function from(): string
    {
        return "\"{$this->table->sqlName()}\"";
    }

    /** @return array{0: ?string, 1: list<mixed>} the condition every query of a collection carries */
    private function scope(): array
    {
        return $this->table->documents ? ['"collection" = ?', [$this->table->name]] : [null, []];
    }

    /** Whether another row has this value in the column. */
    private function taken(string $column, mixed $value, ?int $id): bool
    {
        [$scope, $bindings] = $this->scope();
        return $this->db->value(
            "SELECT id FROM {$this->from()} WHERE {$this->expression($column)} = ? AND id != ?" . (null === $scope ? '' : " AND {$scope}"),
            [$value, $id ?? 0, ...$bindings],
        ) !== null;
    }

    /** @return array{0: string, 1: list<mixed>} */
    private function whereSql(): array
    {
        [$scope, $scopeBindings] = $this->scope();
        $conditions = null === $scope ? $this->where : [[$scope, $scopeBindings], ...$this->where];

        if ([] === $conditions) {
            return ['', []];
        }

        $sql = [];
        $bindings = [];

        foreach ($conditions as [$condition, $values]) {
            $sql[] = $condition;
            array_push($bindings, ...$values);
        }

        return [' WHERE ' . implode(' AND ', $sql), $bindings];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        if ($this->table->documents) {
            /** @var mixed $data */
            $data = json_decode(is_string($row['data'] ?? null) ? $row['data'] : '{}', associative: true);
            unset($row['data'], $row['collection']);
            // A field added after the document was saved reads as its default (like a new column).
            $defaults = array_map(
                static fn (Column $column): mixed => (
                    $column->default ?? match (true) {
                        $column->isList() => [],
                        'toggle' === $column->type => false,
                        default => null,
                    }
                ),
                $this->table->columns,
            );
            $row = [...$row, ...$defaults, ...array_intersect_key(is_array($data) ? $data : [], $this->table->columns)];
        }

        /** @var array<string, mixed> $row */
        $row['id'] = is_scalar($row['id'] ?? null) ? (int) $row['id'] : 0;
        $row['sort'] = is_scalar($row['sort'] ?? null) ? (int) $row['sort'] : 0;

        foreach ($this->table->columns as $name => $column) {
            if (! array_key_exists($name, $row)) {
                continue;
            }

            $row[$name] = $column->fromStorage($row[$name]);
        }

        return $row;
    }

    /** The slug, with -2, -3… until no other row has it. */
    private function uniqueSlug(string $slug, string $column, ?int $id): string
    {
        $candidate = $slug;
        $taken = $this->taken($column, $candidate, $id);

        for ($i = 2; $taken; $i++) {
            $candidate = "{$slug}-{$i}";
            $taken = $this->taken($column, $candidate, $id);
        }

        return $candidate;
    }

    /** @return list<array{0: string, 1: list<mixed>}> */
    private function filterConditions(Column $column, mixed $value): array
    {
        $expr = $this->expression($column->name);

        if ('select' === $column->type) {
            $selected = self::selectFilter($value);

            return null === $selected ? [] : [["{$expr} = ?", [$selected]]];
        }

        if ('multiselect' === $column->type || 'tags' === $column->type) {
            return $this->listFilter($expr, $column, $value);
        }

        if ('toggle' === $column->type) {
            $flag = self::toggleFilter($value);

            return null === $flag ? [] : [["{$expr} = ?", [(int) $flag]]];
        }

        if ('date' === $column->type) {
            return $this->dateFilter($expr, $value);
        }

        if ('reference' === $column->type) {
            /** @var mixed $id */
            $id = ValueType::Integer->clean($value);

            return is_int($id) ? [["{$expr} = ?", [$id]]] : [];
        }

        return [];
    }

    /** @pure */
    private static function selectFilter(mixed $value): ?string
    {
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $selected = trim((string) $value);

        return '' === $selected ? null : $selected;
    }

    /** @pure */
    private static function toggleFilter(mixed $value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value)) {
            return match ($value) {
                1 => true,
                0 => false,
                default => null,
            };
        }

        if (! is_string($value)) {
            return null;
        }

        return match (strtolower(trim($value))) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => null,
        };
    }

    /** @return list<array{0: string, 1: list<mixed>}> */
    private function dateFilter(string $expression, mixed $value): array
    {
        if (! is_array($value)) {
            /** @var mixed $clean */
            $clean = ValueType::Date->clean($value);

            return is_string($clean) ? [["{$expression} = ?", [$clean]]] : [];
        }

        $conditions = [];

        foreach (['from' => '>=', 'to' => '<='] as $bound => $operator) {
            /** @var mixed $clean */
            $clean = ValueType::Date->clean($value[$bound] ?? null);

            if (is_string($clean)) {
                $conditions[] = ["{$expression} {$operator} ?", [$clean]];
            }
        }

        return $conditions;
    }

    /** @return list<array{0: string, 1: list<mixed>}> */
    private function listFilter(string $expression, Column $column, mixed $value): array
    {
        $conditions = [];
        $anyCase = 'tags' === $column->type;

        /** @var mixed $item */
        foreach (is_array($value) ? $value : [$value] as $item) {
            $selected = self::selectFilter($item);

            if (null === $selected) {
                continue;
            }

            $token = (string) json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $pattern = '%' . Db::escapeLike($token) . '%';
            $conditions[] = [$anyCase ? $this->db->likeAnyCase($expression) : $this->db->like($expression), [$pattern]];
        }

        return $conditions;
    }

    /**
     * Converts clean PHP values to their SQL column representations (e.g. list columns to JSON strings).
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function toSqlValues(array $values): array
    {
        $stored = [];

        /** @var mixed $value */
        foreach ($values as $name => $value) {
            $column = $this->table->columns[$name] ?? null;
            $stored[$name] = null === $column ? $value : $column->toStorage($value);
        }

        return $stored;
    }

    /**
     * Converts hydrated booleans back to 1/0 for JSON document storage so integer casts work on MySQL and PostgreSQL.
     *
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     *
     * @pure
     */
    private static function forStorage(array $values): array
    {
        return array_map(static fn (mixed $v): mixed => is_bool($v) ? (int) $v : $v, $values);
    }
}
