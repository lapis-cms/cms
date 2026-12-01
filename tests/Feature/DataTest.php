<?php

declare(strict_types=1);

use Lapis\Data\DataSchema;
use Lapis\Data\DataValidationFailed;
use Lapis\Database\Db;
use Tempest\Http\Status;

it('creates the SQL table from data/*.php on boot', function () {
    expect(Lapis\Tests\Support\SchemaSnapshot::columnTypes($this->container->get(Db::class), 'data_products'))->toMatchArray([
        'id' => 'INTEGER',
        'name' => 'TEXT',
        'price' => 'INTEGER',
        'available' => 'INTEGER',
        'sort' => 'INTEGER',
    ]);
});

it('validates, cleans and stores records', function () {
    $products = $this->table('products');

    $one = $products->create(['name' => '  Physio  session ', 'price' => '12000', 'category' => 'yoga', 'description' => '<p>Good</p><script>x</script>']);

    expect($one)
        ->toMatchArray(['name' => 'Physio session', 'slug' => 'physio-session', 'price' => 12_000, 'available' => true, 'description' => '<p>Good</p>'])
        ->and($one['id'])
        ->toBeInt();

    // Slugs stay unique.
    expect($products->create(['name' => 'Physio session'])['slug'])->toBe('physio-session-2');

    try {
        $products->create(['name' => '', 'price' => 'lots', 'category' => 'other', 'contact' => 'not-an-email']);
        $this->fail('Should not validate');
    } catch (DataValidationFailed $failure) {
        expect(array_keys($failure->errors))->toBe(['name', 'price', 'category', 'contact']);
    }
});

it('queries with where, search, order, pagination', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Pass', 'price' => 55_000]);
    $products->create(['name' => 'Single', 'price' => 12_000]);
    $products->create(['name' => 'Massage', 'price' => 9000, 'category' => 'massage', 'available' => false]);

    expect(array_column($products->where('available', true)->orderBy('price')->get(), 'name'))
        ->toBe(['Single', 'Pass'])
        ->and(array_column($products->where('price', '<', 20_000)->orderBy('price', 'desc')->get(), 'name'))
        ->toBe(['Single', 'Massage'])
        ->and($products->search('ngl')->count())
        ->toBe(1)
        ->and($products->findBy('slug', 'pass')['price'])
        ->toBe(55_000)
        ->and($products->paginate(page: 2, perPage: 2))
        ->toMatchObject(['currentPage' => 2, 'totalPages' => 2, 'totalItems' => 3, 'hasNext' => false, 'previousPage' => 1])
        ->and($products->paginate(page: 9, perPage: 2)->currentPage)
        ->toBe(2);

    // Sortable: the creation order until reordered.
    expect(array_column($products->get(), 'name'))->toBe(['Pass', 'Single', 'Massage']);
    $ids = array_column($products->get(), 'id');
    $products->reorder(array_reverse($ids));
    expect(array_column($products->get(), 'name'))->toBe(['Massage', 'Single', 'Pass']);
});

it('refuses unknown columns and operators (no SQL injection)', function (callable $query) {
    $query($this->table('products'));
})->with([
    'column' => [fn ($t) => $t->where('name"; DROP TABLE data_products; --', 1)->get()],
    'order' => [fn ($t) => $t->orderBy('(SELECT password FROM users)')->get()],
    'operator' => [fn ($t) => $t->where('price', 'OR 1=1 --', 1)->get()],
])->throws(InvalidArgumentException::class);

it('paginates records in a template as the docs show', function () {
    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        $this->table('products')->create(['name' => $name]);
    }

    $html = (string) $this->visit('/catalog?page=2')->assertOk()->body;

    expect($html)
        ->toContain('<article>Gamma</article>')
        ->and($html)
        ->not
        ->toContain('Alpha')
        ->and($html)
        ->toMatch('#<a href="\?page=2"\s+aria-current="page">2</a>#')
        ->and($html)
        ->toMatch('#<a href="\?page=1"\s*>1</a>#');
});

it('shows records on a page and refreshes the page cache on change', function () {
    $this->table('products')->create(['name' => 'Single', 'price' => 12_000]);
    $this->assertSeeText($this->visit('/products'), 'Single');
    $this->assertCached('products');

    $this->table('products')->create(['name' => 'New pass', 'price' => 40_000]);
    $this->assertNotCached('products');
    $this->assertSeeText($this->visit('/products'), 'New pass');
});

it('lets editors manage records through the API', function () {
    $this->actingAsEditor();

    $tables = $this->http->get('/_lapis/api/data')->assertOk()->body['items'];
    $tables = array_column($tables, null, 'name');
    expect($tables['faq'])
        ->toMatchArray(['label' => 'Frequently asked questions', 'title' => 'question'])
        ->and($tables['products'])
        ->toMatchArray(['name' => 'products', 'label' => 'Products', 'title' => 'name', 'sortable' => true, 'count' => 0]);

    $this
        ->api()
        ->post('data/save', ['table' => 'products', 'values' => ['name' => '']])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['errors' => ['name' => 'Required field.']]);

    $record = $this
        ->api()
        ->post('data/save', ['table' => 'products', 'values' => ['name' => 'Pass', 'price' => '55000']])
        ->assertOk()
        ->body['record'];
    $this
        ->api()
        ->post('data/save', ['table' => 'products', 'id' => $record['id'], 'values' => ['price' => '50000']])
        ->assertOk();

    $list = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'q' => 'ass'])->assertOk()->body;
    expect($list['pagination']['total_items'])->toBe(1)->and($list['data'][0]['price'])->toBe(50_000)->and($list['data'][0]['name'])->toBe('Pass');

    $this->api()->post('data/delete', ['table' => 'products', 'id' => $record['id']])->assertOk();
    expect($this->table('products')->count())->toBe(0);

    $this->http->get('/_lapis/api/data/records', ['table' => 'nincs'])->assertNotFound();
});

it('keeps data tables in backups', function () {
    $this->table('products')->create(['name' => 'Stays']);
    $this->console->call('backup --name=data')->assertSuccess();
    $this->table('products')->create(['name' => 'Goes']);

    $this->console->call('backup:restore data --force')->assertSuccess();

    expect(array_column($this->table('products')->get(), 'name'))->toBe(['Stays']);
});

it('recreates data tables for a new or restored database, whatever the caches say', function () {
    $db = $this->container->get(Db::class);
    $db->run('DROP TABLE data_products');
    $db->run('DELETE FROM data_tables');
    $db->run('DELETE FROM lapis_meta');

    $this->container->get(DataSchema::class)->autoMigrate();

    expect($this->table('products')->create(['name' => 'Back again'])['name'])->toBe('Back again');
});
