<?php

declare(strict_types=1);

use Lapis\Data\DataRegistry;
use Lapis\Data\DataSchema;
use Lapis\Data\DataValidationFailed;
use Lapis\Data\Records;
use Lapis\Database\Db;
use Lapis\Paths;
use Tempest\Database\Builder\QueryBuilders\BuildsQuery;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\Database;
use Tempest\Database\PrimaryKey;
use Tempest\Database\Query;
use Tempest\Support\Str\ImmutableString;

// The tables live in their own data/ folder so the fixture site stays as it is.
beforeEach(function () {
    $site = sys_get_temp_dir() . '/lapis-reference-' . bin2hex(random_bytes(4));
    mkdir("{$site}/data", recursive: true);
    $head = "<?php\nuse Lapis\\Data\\Columns\\{Reference, Text};\nuse Lapis\\Data\\Table;\n";
    file_put_contents("{$site}/data/categories.php", "{$head}return new Table('Categories', ['name' => new Text('Name', required: true)]);");
    file_put_contents("{$site}/data/items.php", $head . <<<'PHP'
    return new Table('Items', [
        'name' => new Text('Name', required: true),
        'category_id' => new Reference('Category', table: 'categories', index: true),
        'ghost_id' => new Reference('Ghost', table: 'nope'),
    ], title: 'name');
    PHP);
    file_put_contents("{$site}/data/notes.php", $head . <<<'PHP'
    return new Table('Notes', [
        'title' => new Text('Title'),
        'category' => new Reference('Category', table: 'categories', label: 'name'),
    ], documents: true);
    PHP);

    $registry = new DataRegistry(new Paths($site), null);
    $this->container->singleton(DataRegistry::class, $registry);
    new DataSchema($this->container->get(Db::class), $registry)->apply(destructive: false);

    $categories = $this->table('categories');
    $this->bread = $categories->create(['name' => 'Bread'])['id'];
    $this->coffee = $categories->create(['name' => 'Coffee'])['id'];

    // Records of a table on a Db that counts its SELECTs.
    $this->counting = function (string $table, int &$selects): Records {
        $inner = $this->container->get(Database::class);
        $counting = new class($inner, $selects) implements Database {
            public DatabaseDialect $dialect {
                get => $this->inner->dialect;
            }

            public string|UnitEnum|null $tag {
                get => $this->inner->tag;
            }

            public function __construct(
                private Database $inner,
                private int &$selects,
            ) {}

            public function execute(BuildsQuery|Query $query): void
            {
                $this->inner->execute($query);
            }

            public function getLastInsertId(): ?PrimaryKey
            {
                return $this->inner->getLastInsertId();
            }

            public function fetch(BuildsQuery|Query $query): array
            {
                $this->selects++;

                return $this->inner->fetch($query);
            }

            public function fetchFirst(BuildsQuery|Query $query): ?array
            {
                $this->selects++;

                return $this->inner->fetchFirst($query);
            }

            public function withinTransaction(callable $callback): bool
            {
                return $this->inner->withinTransaction($callback);
            }

            public function getRawSql(Query $query): ImmutableString
            {
                return $this->inner->getRawSql($query);
            }
        };

        return new Records($this->container->get(DataRegistry::class)->get($table), new Db($counting, $this->container->get(DatabaseConfig::class)));
    };
});

it('creates an integer column for a reference', function () {
    expect($this->container->get(Db::class)->columns('data_items'))->toContain('category_id', 'ghost_id');
});

it('validates referenced records on write', function () {
    $items = $this->table('items');

    expect($items->create(['name' => 'Rye', 'category_id' => (string) $this->bread])['category_id'])
        ->toBe($this->bread)
        ->and($items->create(['name' => 'Loose', 'category_id' => ''])['category_id'])
        ->toBeNull();

    $errors = static function (callable $write): array {
        try {
            $write();
        } catch (DataValidationFailed $failure) {
            return $failure->errors;
        }

        return [];
    };

    expect($errors(fn () => $items->create(['name' => 'Bad', 'category_id' => 999])))
        ->toBe(['category_id' => 'Choose an existing record.'])
        ->and($errors(fn () => $items->create(['name' => 'Bad', 'category_id' => 'abc'])))
        ->toHaveKey('category_id')
        ->and($errors(fn () => $items->create(['name' => 'Ghost', 'ghost_id' => 1])))
        ->toHaveKey('ghost_id')
        ->and($errors(fn () => $items->update($items->first()['id'], ['category_id' => 999])))
        ->toHaveKey('category_id');
});

it('validates referenced ids on CSV import and exports the id', function () {
    $items = $this->table('items');

    $bad = $items->importCsv("name;category_id\nRye;{$this->bread}\nOdd;999\n");
    expect($bad['imported'])
        ->toBe(0)
        ->and($bad['errors'])
        ->toBe([['row' => 3, 'errors' => ['category_id' => 'Choose an existing record.']]]);

    expect($items->importCsv("name;category_id\nRye;{$this->bread}\nPlain;\n")['imported'])->toBe(2)->and($items->exportCsv())->toContain("Rye;{$this->bread};");
});

it('filters by a reference column', function () {
    $items = $this->table('items');
    $items->create(['name' => 'Rye', 'category_id' => $this->bread]);
    $items->create(['name' => 'Espresso', 'category_id' => $this->coffee]);
    $items->create(['name' => 'Water']);

    expect(array_column($items->filter(['category_id' => $this->coffee])->get(), 'name'))
        ->toBe(['Espresso'])
        ->and(array_column($items->filter(['category_id' => (string) $this->bread])->get(), 'name'))
        ->toBe(['Rye'])
        ->and($items->filter(['category_id' => ''])->count())
        ->toBe(3)
        ->and($items->filter(['category_id' => 'x'])->count())
        ->toBe(3);
});

it('eager loads referenced records without N+1 queries', function () {
    $items = $this->table('items');

    foreach (['Rye', 'Sourdough', 'Baguette'] as $name) {
        $items->create(['name' => $name, 'category_id' => $this->bread]);
    }

    $items->create(['name' => 'Espresso', 'category_id' => $this->coffee]);
    $items->create(['name' => 'Water']);

    $selects = 0;
    $rows = ($this->counting)('items', $selects)->with('category_id')->get();

    expect($selects)
        ->toBe(2)
        ->and(array_column($rows, 'category', 'name'))
        ->toHaveCount(5)
        ->and(array_map(static fn (array $row): ?string => $row['category']['name'] ?? null, array_column($rows, null, 'name')))
        ->toBe(['Water' => null, 'Espresso' => 'Coffee', 'Baguette' => 'Bread', 'Sourdough' => 'Bread', 'Rye' => 'Bread'])
        ->and($rows[0]['category_id'])
        ->toBeNull();

    $loaded = $items->with('category_id');
    $rye = $items->findBy('name', 'Rye')['id'];

    expect($loaded->find($rye)['category']['name'])
        ->toBe('Bread')
        ->and($loaded->findBy('name', 'Espresso')['category']['name'])
        ->toBe('Coffee')
        ->and($loaded->where('name', 'Rye')->first()['category']['id'])
        ->toBe($this->bread)
        ->and(array_column($loaded->paginate(1, 2)->data, 'category'))
        ->toHaveCount(2)
        ->and($items->with(['kind' => 'category_id'])->find($rye)['kind']['name'])
        ->toBe('Bread')
        ->and($items->find($rye))
        ->not->toHaveKey('category');

    // A deleted target reads as null.
    $this->table('categories')->delete($this->coffee);
    expect($loaded->findBy('name', 'Espresso'))->toMatchArray(['category_id' => $this->coffee, 'category' => null]);
});

it('rejects with() on a column that is not a reference', function () {
    $this->table('items')->with('name');
})->throws(InvalidArgumentException::class);

it('eager loads and filters on document collections', function () {
    $notes = $this->table('notes');
    $notes->create(['title' => 'Fresh', 'category' => $this->bread]);
    $notes->create(['title' => 'Strong', 'category' => $this->coffee]);
    $notes->create(['title' => 'Lost']);

    $selects = 0;
    $rows = ($this->counting)('notes', $selects)->with('category')->get();

    expect($selects)
        ->toBe(2)
        ->and(array_map(static fn (array $row): ?string => $row['category_record']['name'] ?? null, array_column($rows, null, 'title')))
        ->toBe(['Lost' => null, 'Strong' => 'Coffee', 'Fresh' => 'Bread'])
        ->and(array_column($notes->filter(['category' => $this->coffee])->get(), 'title'))
        ->toBe(['Strong']);

    try {
        $notes->create(['title' => 'Bad', 'category' => 999]);
        $this->fail('Should not validate');
    } catch (DataValidationFailed $failure) {
        expect($failure->errors)->toHaveKey('category');
    }
});

it('gives the editor the referenced titles and filters by them', function () {
    $items = $this->table('items');
    $items->create(['name' => 'Rye', 'category_id' => $this->bread]);
    $items->create(['name' => 'Espresso', 'category_id' => $this->coffee]);

    $this->actingAsEditor();

    $tables = array_column($this->http->get('/_lapis/api/data')->assertOk()->body['items'], null, 'name');
    $column = array_column($tables['items']['columns'], null, 'name')['category_id'];
    $notes = array_column($tables['notes']['columns'], null, 'name')['category'];

    expect($column)
        ->toMatchArray(['type' => 'reference', 'table' => 'categories', 'options' => [$this->bread => 'Bread', $this->coffee => 'Coffee']])
        ->and($notes['options'])
        ->toBe([$this->bread => 'Bread', $this->coffee => 'Coffee'])
        ->and(array_column($tables['items']['columns'], null, 'name')['ghost_id']['options'])
        ->toBeEmpty();

    $filtered = $this->http->get('/_lapis/api/data/records', ['table' => 'items', 'filter' => ['category_id' => (string) $this->coffee]])->assertOk()->body;
    expect(array_column($filtered['data'], 'name'))->toBe(['Espresso']);

    $this
        ->api()
        ->post('data/save', ['table' => 'items', 'values' => ['name' => 'Odd', 'category_id' => '999']])
        ->assertStatus(Tempest\Http\Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['errors' => ['category_id' => 'Choose an existing record.']]);
});
