<?php

declare(strict_types=1);

namespace Lapis\Data;

use Lapis\Content\PageRepository;
use Lapis\SiteCodeWasInvalid;

use function array_filter;
use function array_key_exists;
use function array_key_first;
use function array_map;
use function in_array;
use function is_scalar;
use function preg_match;
use function str_replace;

/**
 * A data table, declared like a Tempest config in data/{name}.php:
 *
 *   use Lapis\Data\Table;
 *   use Lapis\Data\Columns\{Image, Integer, RichText, Select, Slug, Text, Toggle};
 *
 *   return new Table(
 *       label: 'Products',
 *       columns: [
 *           'name' => new Text('Name', required: true),
 *           'slug' => new Slug(from: 'name'),
 *           'price' => new Integer('Price', index: true),
 *           'category' => new Select('Category', ['yoga' => 'Yoga', 'massage' => 'Massage']),
 *           'image' => new Image('Image'),
 *           'description' => new RichText('Description'),
 *           'available' => new Toggle('Available', default: true),
 *       ],
 *       title: 'name',
 *       sortable: true,
 *   );
 *
 * Lapis creates and changes the SQL table (data_{name}) from it; the editor
 * gets a form for its records (toolbar → Data). In templates:
 * $cms->data('products')->where('available', true)->orderBy('price')->get().
 */
// @mago-expect lint:cyclomatic-complexity a data table definition, checked where it is declared so a mistake points at the site's file.
final class Table
{
    /** Set by the registry from the file name (data/products.php → products). */
    public string $name = '';

    /** @var array<string, Column> */
    public readonly array $columns;

    /**
     * @param array<string, Column> $columns name => column (checked: data/*.php is the site's code)
     *
     * A column or a title that is not allowed is a bug in the site's code (SiteCodeWasInvalid).
     */
    public function __construct(
        public readonly string $label,
        array $columns,
        /** The column shown in lists; the first text or slug column when null. */
        public readonly ?string $title = null,
        /** Order by hand (drag in the editor) instead of by creation. */
        public readonly bool $sortable = false,
        /**
         * Stored as JSON documents in one shared table (data_documents): fields
         * can change freely, no migrations. Fine for small lists (FAQ, team,
         * references); for thousands of records or heavy filtering use a normal table.
         */
        public readonly bool $documents = false,
    ) {
        $checked = [];

        /** @var mixed $column */
        foreach ($columns as $name => $column) {
            if (! $column instanceof Column) {
                throw new SiteCodeWasInvalid("Column {$name} of table {$label} must be a " . Column::class . ' (see Lapis\\Data\\Columns)');
            }

            /** @var array-key $name */
            $valid = 1 === preg_match('/^[a-z][a-z0-9_]{0,40}$/', (string) $name);
            $invalid = ! $valid || in_array($name, ['id', 'created_at', 'updated_at', 'sort'], strict: true);

            if ($invalid) {
                throw new SiteCodeWasInvalid("Invalid column name: {$name}");
            }

            $name = (string) $name;
            $column->name = $name;
            $checked[$name] = $column;
        }

        if (null !== $title && ! array_key_exists($title, $checked)) {
            throw new SiteCodeWasInvalid("The title column {$title} is not a column of table {$label}");
        }

        $this->columns = $checked;
    }

    /**
     * Checks and cleans the input by the columns (no database: slugs and
     * unique columns are not checked against stored records).
     *
     * @param array<array-key, mixed> $input
     * @return array<string, mixed>
     *
     * @throws DataValidationFailed with the messages by field
     */
    public function check(array $input): array
    {
        $values = [];
        $errors = [];

        foreach ($this->columns as $name => $column) {
            /** @var mixed $value */
            [$value, $error] = $column->clean($input[$name] ?? $column->default);

            if ('slug' === $column->type && (null === $value || '' === $value) && null !== $column->from) {
                /** @var mixed $source */
                $source = $input[$column->from] ?? '';
                $slug = PageRepository::slugify(is_scalar($source) ? (string) $source : '');
                $value = '' === $slug ? null : $slug;
            }

            if (null !== $error) {
                $errors[$name] = $error;
            }

            $values[$name] = 'toggle' === $column->type ? 1 === $value : $value;
        }

        if ([] !== $errors) {
            throw new DataValidationFailed($errors);
        }

        return $values;
    }

    /**
     * The table's name in the database: data_<name>, or the shared data_documents.
     *
     * @mutation-free
     */
    public function sqlName(): string
    {
        return $this->documents ? 'data_documents' : 'data_' . str_replace('-', replace: '_', subject: $this->name);
    }

    /** A declared column, null if none has this name. */
    public function column(string $name): ?Column
    {
        return $this->columns[$name] ?? null;
    }

    /**
     * id, created_at, updated_at, sort and the declared columns.
     *
     * @mutation-free
     */
    public function hasColumn(string $name): bool
    {
        return array_key_exists($name, $this->columns) || in_array($name, ['id', 'created_at', 'updated_at', 'sort'], strict: true);
    }

    /** The column a row is named by: the declared one, else the first text or slug column, else id. */
    public function titleColumn(): string
    {
        return $this->title ?? array_key_first(array_filter($this->columns, static fn (Column $c): bool => in_array($c->type, ['text', 'slug'], strict: true))) ?? 'id';
    }

    /**
     * The parts of the definition that make up the SQL schema.
     *
     * @return array<string, array{type: string, unique: bool, index: bool}>
     */
    public function schema(): array
    {
        if ($this->documents) {
            return ['__documents' => ['type' => 'JSON', 'unique' => false, 'index' => false]];
        }

        return array_map(
            /** @return array{type: string, unique: bool, index: bool} */
            static fn (Column $c): array => ['type' => $c->sqlType(), 'unique' => $c->unique, 'index' => $c->index],
            $this->columns,
        );
    }
}
