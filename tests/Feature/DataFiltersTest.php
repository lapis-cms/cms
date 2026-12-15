<?php

declare(strict_types=1);

use Lapis\Data\Columns\Date;
use Lapis\Data\Columns\Select;
use Lapis\Data\Columns\Text;
use Lapis\Data\Columns\Toggle;
use Lapis\Data\Records;
use Lapis\Data\Table;
use Lapis\Database\Db;

it('filters records by a select column through the data API', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Morning Yoga', 'category' => 'yoga']);
    $products->create(['name' => 'Deep Massage', 'category' => 'massage']);
    $products->create(['name' => 'Gift Card']);

    $this->actingAsEditor();

    $yoga = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['category' => 'yoga']])->assertOk()->body;
    expect($yoga['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($yoga['data'], 'name'))
        ->toBe(['Morning Yoga']);

    $massage = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['category' => 'massage']])->assertOk()->body;
    expect($massage['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($massage['data'], 'name'))
        ->toBe(['Deep Massage']);

    // Empty option ("All") leaves the table unfiltered.
    $all = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['category' => '']])->assertOk()->body;
    expect($all['pagination']['total_items'])->toBe(3);

    $missing = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['category' => 'pilates']])->assertOk()->body;
    expect($missing['pagination']['total_items'])->toBe(0)->and($missing['data'])->toBeEmpty();
});

it('filters records by a toggle column through the data API', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Open Class', 'available' => true]);
    $products->create(['name' => 'Paused Class', 'available' => false]);
    $products->create(['name' => 'Archived Class', 'available' => false]);

    $this->actingAsEditor();

    foreach (['1', 'true', 'yes'] as $truthy) {
        $onlyAvailable = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['available' => $truthy]])->assertOk()->body;
        expect($onlyAvailable['pagination']['total_items'])
            ->toBe(1)
            ->and(array_column($onlyAvailable['data'], 'name'))
            ->toBe(['Open Class']);
    }

    foreach (['0', 'false', 'no'] as $falsy) {
        $unavailable = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['available' => $falsy]])->assertOk()->body;
        expect($unavailable['pagination']['total_items'])
            ->toBe(2)
            ->and(array_column($unavailable['data'], 'name'))
            ->toBe(['Paused Class', 'Archived Class']);
    }

    // Empty or unrecognized boolean strings do not accidentally filter as false.
    foreach (['', 'invalid'] as $ignored) {
        $all = $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['available' => $ignored]])->assertOk()->body;
        expect($all['pagination']['total_items'])->toBe(3);
    }
});

it('filters records by a date column (from, to, range and exact) through the data API', function () {
    $closed = $this->table('closed-days');
    $closed->create(['day' => '2026-01-01', 'reason' => 'New Year']);
    $closed->create(['day' => '2026-05-01', 'reason' => 'Labour Day']);
    $closed->create(['day' => '2026-12-25', 'reason' => 'Christmas']);

    $this->actingAsEditor();

    $from = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => ['from' => '2026-05-01']]])->assertOk()->body;
    expect($from['pagination']['total_items'])
        ->toBe(2)
        ->and(array_column($from['data'], 'reason'))
        ->toBe(['Christmas', 'Labour Day']);

    $to = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => ['to' => '2026-05-01']]])->assertOk()->body;
    expect($to['pagination']['total_items'])
        ->toBe(2)
        ->and(array_column($to['data'], 'reason'))
        ->toBe(['Labour Day', 'New Year']);

    $range = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => ['from' => '2026-02-01', 'to' => '2026-11-30']]])->assertOk()->body;
    expect($range['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($range['data'], 'reason'))
        ->toBe(['Labour Day']);

    $exact = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => '2026-01-01']])->assertOk()->body;
    expect($exact['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($exact['data'], 'reason'))
        ->toBe(['New Year']);

    $emptyRange = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => ['from' => '2026-10-01', 'to' => '2026-01-01']]])->assertOk()->body;
    expect($emptyRange['pagination']['total_items'])->toBe(0);

    // Invalid dates are ignored safely instead of breaking SQL or matching incorrectly.
    $invalid = $this->http->get('/_lapis/api/data/records', ['table' => 'closed-days', 'filter' => ['day' => ['from' => 'not-a-date', 'to' => '2026-02-30']]])->assertOk()->body;
    expect($invalid['pagination']['total_items'])->toBe(3);
});

it('combines filters with text search across columns', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Morning Flow', 'category' => 'yoga', 'available' => true]);
    $products->create(['name' => 'Evening Flow', 'category' => 'yoga', 'available' => true]);
    $products->create(['name' => 'Morning Deep', 'category' => 'massage', 'available' => true]);
    $products->create(['name' => 'Morning Closed', 'category' => 'yoga', 'available' => false]);

    $this->actingAsEditor();

    $combined = $this->http
        ->get('/_lapis/api/data/records', [
            'table' => 'products',
            'q' => 'morning',
            'filter' => ['category' => 'yoga', 'available' => '1'],
        ])
        ->assertOk()
        ->body;

    expect($combined['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($combined['data'], 'name'))
        ->toBe(['Morning Flow']);

    $closed = $this->table('closed-days');
    $closed->create(['day' => '2026-05-01', 'reason' => 'Spring holiday']);
    $closed->create(['day' => '2026-08-20', 'reason' => 'Summer holiday']);
    $closed->create(['day' => '2026-05-15', 'reason' => 'Maintenance']);

    $dateSearch = $this->http
        ->get('/_lapis/api/data/records', [
            'table' => 'closed-days',
            'q' => 'holiday',
            'filter' => ['day' => ['from' => '2026-01-01', 'to' => '2026-06-30']],
        ])
        ->assertOk()
        ->body;

    expect($dateSearch['pagination']['total_items'])
        ->toBe(1)
        ->and(array_column($dateSearch['data'], 'reason'))
        ->toBe(['Spring holiday']);
});

it('ignores unknown, non-filterable and SQL-injection filter inputs safely', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Pass', 'price' => 55_000, 'category' => 'yoga', 'available' => true]);
    $products->create(['name' => 'Massage', 'price' => 9000, 'category' => 'massage', 'available' => false]);

    $this->actingAsEditor();

    // Non-filterable declared columns, system columns and SQL-injection column names are ignored.
    $result = $this->http
        ->get('/_lapis/api/data/records', [
            'table' => 'products',
            'filter' => [
                'unknown_column' => 'x',
                'price' => '55000',
                'name' => 'Pass',
                'id' => '1',
                'sort' => '10',
                'name"; DROP TABLE data_products; --' => '1',
                'category) OR 1=1 --' => 'yoga',
            ],
        ])
        ->assertOk()
        ->body;

    expect($result['pagination']['total_items'])->toBe(2);

    // SQL injection attempts in values are bound cleanly and match nothing.
    $injectedValue = $this->http
        ->get('/_lapis/api/data/records', [
            'table' => 'products',
            'filter' => ['category' => "' OR '1'='1"],
        ])
        ->assertOk()
        ->body;

    expect($injectedValue['pagination']['total_items'])->toBe(0);

    // Malformed shapes (non-array filter, nested array for select/toggle) do not error.
    $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => 'not-an-array'])->assertOk();
    $this->http->get('/_lapis/api/data/records', ['table' => 'products', 'filter' => ['category' => ['yoga'], 'available' => ['1']]])->assertOk();

    expect($products->count())->toBe(2);
});

it('supports immutable filter() on normal tables and document collections', function () {
    $products = $this->table('products');
    $products->create(['name' => 'Morning Yoga', 'category' => 'yoga', 'available' => true]);
    $products->create(['name' => 'Paused Yoga', 'category' => 'yoga', 'available' => false]);

    $yogaOnly = $products->filter(['category' => 'yoga']);
    expect($yogaOnly->count())
        ->toBe(2)
        ->and($yogaOnly->filter(['available' => true])->count())
        ->toBe(1)
        ->and($products->filter(null)->count())
        ->toBe(2)
        ->and($products->filter('invalid')->count())
        ->toBe(2);

    // Document collections store fields in JSON and filter across dialects identically.
    $events = new Table(
        label: 'Events',
        columns: [
            'title' => new Text('Title', required: true),
            'kind' => new Select('Kind', ['workshop' => 'Workshop', 'retreat' => 'Retreat']),
            'published' => new Toggle('Published', default: true),
            'starts_on' => new Date('Starts on'),
        ],
        documents: true,
    );
    $events->name = 'events';

    $records = new Records($events, $this->container->get(Db::class));
    $records->create(['title' => 'Spring Workshop', 'kind' => 'workshop', 'published' => true, 'starts_on' => '2026-04-10']);
    $records->create(['title' => 'Autumn Retreat', 'kind' => 'retreat', 'published' => true, 'starts_on' => '2026-10-05']);
    $records->create(['title' => 'Draft Workshop', 'kind' => 'workshop', 'published' => false, 'starts_on' => '2026-04-20']);

    expect(array_column($records->filter(['kind' => 'workshop', 'published' => true])->get(), 'title'))
        ->toBe(['Spring Workshop'])
        ->and(array_column($records->filter(['published' => false])->get(), 'title'))
        ->toBe(['Draft Workshop'])
        ->and(array_column(
            $records
                ->filter(['starts_on' => ['from' => '2026-04-01', 'to' => '2026-04-30']])
                ->search('draft')
                ->get(),
            'title',
        ))
        ->toBe(['Draft Workshop']);
});
