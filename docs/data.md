---
title: Data tables
description: Define records such as products or events, display them on a page and let editors update them.
section: Data and code
order: 10
---

# Data tables

Use a data table when several items share the same fields. For example, each product might have a name, a price and a photo.

Create a PHP file in `data/` that returns a `Table` object. Lapis creates the database table and updates its structure when you change the definition. Use the query builder to display records in templates. Editors can manage the records in the Data panel.

## Defining a table

Each column is an object with a label, and its type decides how it is stored, validated and edited:

```php
<?php // data/products.php
use Lapis\Data\Columns\{Image, Integer, RichText, Select, Slug, Text, Toggle};
use Lapis\Data\Table;

return new Table(
    label: 'Products',
    columns: [
        'name' => new Text('Name', required: true),
        'slug' => new Slug(from: 'name'),             // unique; from the name when empty
        'price' => new Integer('Price', index: true),
        'category' => new Select('Category', ['yoga' => 'Yoga', 'massage' => 'Massage']),
        'image' => new Image('Image'),
        'description' => new RichText('Description'),
        'available' => new Toggle('Available', default: true, index: true),
    ],
    title: 'name',                                    // shown in the list
    sortable: true,                                   // order by hand
);
```

These column types are available in `Lapis\Data\Columns`: `Text`, `Textarea`, `RichText`, `Slug`, `Integer`, `Decimal`, `Toggle`, `Date`, `DateTime`, `Select`, `MultiSelect`, `Tags`, `Image`, `Gallery`, `File`, `Url`, `Email` and `Reference`. Columns accept common options such as `required:`, `default:`, `index:`, `unique:`, `max:` and `help:`. Every table also gets `id`, `sort`, `created_at` and `updated_at` automatically.

### References to other tables

A `Reference` column stores the `id` of a record in another data table:

```php
use Lapis\Data\Columns\Reference;

'category_id' => new Reference('Category', table: 'categories', required: true, index: true),
'venue_id' => new Reference('Venue', table: 'venues', label: 'title', nullable: true),
```

The first argument is the column's label in the editor. `table:` names the target table, and `label:` names the target's column shown in the editor (its title column when left out). The column is optional unless `required: true` (or `nullable: false`). Every write, from PHP, the editor or a CSV import, checks that the target table exists and has a record with that id, so an unknown id fails with a validation error. An empty value is fine when the column is optional. Editors pick the record by its title, and the list and the filter bar show titles instead of ids.

### Multi-value and file columns

Four column types handle lists of values and uploaded files:

```php
use Lapis\Data\Columns\{File, Gallery, MultiSelect, Tags};

'features' => new MultiSelect('Features', ['wifi' => 'Wi-Fi', 'terrace' => 'Terrace', 'dog' => 'Dog-friendly'], max: 3),
'tags' => new Tags('Tags', max: 10, maxLength: 40),
'photos' => new Gallery('Photos', max: 12),
'attachment' => new File('Attachment', extensions: ['pdf', 'zip', 'docx']),
```

`MultiSelect`, `Tags` and `Gallery` are stored as JSON in SQL and returned as plain PHP `list<string>` arrays when reading records. Duplicates are removed while keeping the order, and empty values always read back as `[]`. `Gallery` and `File` validate safe paths without directory traversal, and `File` checks the extension when `extensions:` is set. Both `Gallery` and `File` are tracked by the media library so files used in records are never reported as unused. In CSV exports, list columns are written as comma-separated values (or JSON when an item contains a comma) and parsed back on import.

To start a new definition, let the console write the file:

```bash
./lapis make:table events
```

### The schema

The database table (`data_products` here) is created by itself, and a new column in the definition adds a column to it. Lapis never drops anything by itself. To drop a column or a table, look at the differences first, then apply them:

```bash
./lapis data:status
./lapis data:migrate --force
```

## Querying

In templates and page functions, `$cms->data()` returns a query builder for a table:

```php
$products = $cms->data('products')
    ->where('available', true)
    ->where('price', '<', 200)
    ->orderBy('price')
    ->get();
```

Choose a method for each part of your query:

| Task | Methods |
|---|---|
| Match values or search text | `->whereIn($column, $values)`, `->search($q)`, `->filter($filters)` |
| Sort results | `->orderBy($column, $direction = 'asc')`. Use `'desc'` for descending order. Chain calls to sort by more columns. |
| Limit results | `->limit($n)`, `->offset($n)`, `->paginate(page: 2, perPage: 12)` |
| Get a record or count | `->first()`, `->find($id)`, `->findBy('slug', $slug)`, `->count()` |
| Change records | `->create([...])`, `->update($id, [...])`, `->delete($id)`, `->reorder($ids)` |

`->where()` accepts `=`, `!=`, `<`, `>`, `<=`, `>=` and `like`. With `null`, it checks `IS NULL` or `IS NOT NULL`.

Use `->filter($filters)` with `Select`, `MultiSelect`, `Tags`, `Toggle`, `Date` and `Reference` columns. For example:

- Match several fields: `['category' => 'yoga', 'features' => 'wifi', 'tags' => 'vegan', 'available' => true, 'venue_id' => 3]`.
- Match a date range: `['day' => ['from' => '2026-01-01', 'to' => '2026-12-31']]`.

You can pass `$cms->query('filter')` directly to `->filter()`. It ignores unknown columns and columns that do not support filtering. Writes accept only columns in the table definition.

Each query builder call returns a new query. You can reuse the same starting query for several tasks:

```php
$available = $cms->data('products')->where('available', true);
$cheap = $available->where('price', '<', 200)->get();   // $available is unchanged
$count = $available->count();
```

To check input without writing, call `->validate($input, $id)` (passing an existing `$id` allows partial updates and ignores that record in uniqueness checks), which returns `[$values, $errors]`. For programmatic CSV handling, `->exportCsv()` returns the table's CSV string and `->importCsv($csv, dryRun: false)` validates and imports rows atomically, returning `['imported' => …, 'errors' => …, 'ignored' => …]`.

Every `create()` and `update()` dispatches `DataSaving` before writing (call `$event->fail($message, $field)` to reject it with `DataValidationFailed`), and every `create()`, `update()`, `delete()` or `reorder()` dispatches `DataChanged`, see [Events](plugins.md#events).

### Loading referenced records

`->with()` loads the records that `Reference` columns point at, with one `WHERE id IN (...)` query per column instead of one query per record. It works with `->get()`, `->first()`, `->find()`, `->findBy()` and `->paginate()`, on normal tables and on schemaless collections alike:

```php
$products = $cms->data('products')->with('category_id')->get();
$products[0]['category']['name'];   // the category record, or null

$product = $cms->data('products')->with(['cat' => 'category_id'])->find($id);
$product['cat'];
```

The key of the loaded record follows one rule. A column named `something_id` puts it under `something`, unless `something` is itself a column of the table. In every other case the key is the column name with `_record` added, so `author` gives `author_record`. Pass an array (`['cat' => 'category_id']`) to choose the key yourself. When the referenced record does not exist (it was deleted, or the column is empty), the key holds `null`. The column itself keeps the integer id.

`->paginate()` gives Tempest's `PaginatedData`: the records in `data`, and `currentPage`, `totalPages`, `totalItems`, `hasNext`, `nextPage`, `hasPrevious`, `previousPage` and `pageRange` (the page numbers to link). A page past the last one gives the last one. Pass it to `<x-pagination :pages="$products" />` for accessible previous, page number and next links (or `$cms->paginate($items, perPage: 12)` and `$cms->paginatePages(under: 'blog', perPage: 10)` for arrays and pages).

```php
<?php // pages/products.php
use Lapis\Routing\Get;

$load = #[Get] fn ($cms) => ['products' => $cms->data('products')
    ->search($cms->query('q'))
    ->filter($cms->query('filter'))
    ->paginate(page: (int) $cms->query('page', 1), perPage: 12)];
?>
<article :foreach="$products->data as $product">{{ $product['name'] }}</article>
<x-pagination :pages="$products" />
```

To build a page for every record, use a [loader](page-functions.md#loaders-and-data-driven-pages).

## Editing and keeping the data

Editors find the tables in the toolbar under Data. They can list, search, filter and order the records, and edit them in a form made from the definition, with errors shown per field. Tables with `Select`, `MultiSelect`, `Toggle`, `Date` or `Reference` columns automatically show filter controls above the list (option dropdowns, All/Yes/No toggles and date ranges), with ordering paused while search or filters are active.

- **CSV**: the Data panel has Export CSV and Import CSV buttons for the open table, and the console has `./lapis data:export <table> [--output=file.csv]` and `./lapis data:import <table> <file.csv> [--dry-run]`. The file is UTF-8 (a BOM is fine) with `;` or `,` between the cells, and its first row names the columns as in the definition (unknown ones are ignored). Every row goes through the column validation, so an import is all or nothing: if a row is invalid, nothing is stored and the errors come with their row numbers (`--dry-run` only checks). An import adds rows, it never changes or deletes existing ones, and the web upload takes 5 MB at most. `Reference` columns export the integer id, and an import checks that each id exists in the target table. In an export, text that starts like a spreadsheet formula (`=`, `+`, `-`, `@`) gets a leading `'`, which the import takes off again.
- `./lapis backup` includes the tables.
- A change to a record forgets only the cached pages that read its table, so they show the new data at once and every other page stays cached. See [Page cache tags](page-functions.md#page-cache-tags).
- In tests, `$this->table('products')->create([...])` adds records.

## Schemaless collections

With `documents: true`, a table keeps its records as JSON in a shared `data_documents` table. Adding, removing or renaming a field then needs no migration, and older records show a new field's default. The query builder, the editor panel and the validation work the same way.

> [!NOTE]
> JSON fields have no index. For large amounts of data and heavy filtering, a normal table is the better choice. When a schemaless definition is removed, its records stay until `data:migrate --force`.

## Tempest models and migrations

When a table needs a class of its own, for relations, your own methods or complex queries, write a Tempest model and a migration in the site's `app/` folder. The site's `composer.json` maps the `App\` namespace to `app/` (the starter site has it), and Tempest discovery finds the classes.

```php
<?php // app/Models/Booking.php
namespace App\Models;

#[Table('bookings')]
final class Booking
{
    use IsDatabaseModel;

    public PrimaryKey $id;

    public function __construct(public string $name = '', public string $day = '', public int $people = 1) {}
}
```

```php
<?php // app/Migrations/CreateBookingsTable.php
final class CreateBookingsTable implements MigratesUp, MigratesDown
{
    public string $name = '2026-11-24_create_bookings_table';

    public function up(): QueryStatement
    {
        return new CreateTableStatement('bookings')->primary()->text('name')->text('day')->integer('people', default: 1);
    }

    public function down(): QueryStatement { return new DropTableStatement('bookings'); }
}
```

In templates and page functions, use the model as usual: `Booking::select()->orderBy('day')->all()` or `Booking::create(...$values)`.

New migrations run by themselves on boot, after Lapis's own (theirs are named `0000-00-01_lapis_…`, so they sort first), but only `up`. `./lapis migrate:status` lists them. To roll back, run `./lapis tempest migrate:down`, which rolls back every migration that has a `down`. The tables live in the same database, so `./lapis backup` includes them, but the editor's Data panel only shows the tables of `data/*.php`.

> [!WARNING]
> Tempest's `migrate:fresh` is not available in Lapis. It drops every table of the database, Lapis's own content included.
