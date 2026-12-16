<?php

declare(strict_types=1);

use Lapis\Content\MediaReferences;
use Lapis\Data\Columns\File;
use Lapis\Data\Columns\Gallery;
use Lapis\Data\Columns\MultiSelect;
use Lapis\Data\Columns\Tags;
use Lapis\Data\DataRegistry;
use Lapis\Data\DataSchema;
use Lapis\Data\DataValidationFailed;
use Lapis\Data\Records;
use Lapis\Data\Table;
use Lapis\Database\Db;
use Lapis\Paths;
use Lapis\Tests\Support\SchemaSnapshot;
use Tempest\Container\Container;

$createdFixtures = [];

afterEach(function () use (&$createdFixtures): void {
    foreach ($createdFixtures as $file) {
        if (! is_file($file)) {
            continue;
        }

        unlink($file);
    }

    $createdFixtures = [];
});

$registerPlaces = static function (Container $container, string $name, string $storage = 'sql') use (&$createdFixtures): Records {
    $paths = $container->get(Paths::class);
    $docsFlag = 'documents' === $storage ? 'true' : 'false';
    $file = $paths->root('data', "{$name}.php");
    $createdFixtures[] = $file;
    file_put_contents(
        $file,
        <<<PHP
        <?php
        use Lapis\Data\Columns\{File, Gallery, MultiSelect, Tags, Text};
        use Lapis\Data\Table;

        return new Table(
            label: 'Places',
            columns: [
                'name' => new Text('Name', required: true),
                'features' => new MultiSelect('Features', [
                    'wifi' => 'Wi-Fi',
                    'free-wifi' => 'Free Wi-Fi',
                    'terrace' => 'Terrace',
                    'dog' => 'Dog-friendly',
                ], max: 3),
                'tags' => new Tags('Tags', max: 5, maxLength: 20),
                'photos' => new Gallery('Photos', max: 4),
                'brochure' => new File('Brochure', extensions: ['pdf', 'zip', 'docx']),
            ],
            title: 'name',
            documents: {$docsFlag},
        );
        PHP,
    );

    foreach ([DataRegistry::class, DataSchema::class, MediaReferences::class] as $class) {
        $container->unregister($class);
    }

    $registry = $container->get(DataRegistry::class);
    $container->get(DataSchema::class)->apply(destructive: false);

    return new Records($registry->get($name), $container->get(Db::class));
};

it('creates TEXT SQL columns and hydrates native PHP lists on SQL tables and document collections', function (string $storage) use ($registerPlaces) {
    $name = "places-{$storage}";
    $places = $registerPlaces($this->container, $name, $storage);

    if ('sql' === $storage) {
        expect(SchemaSnapshot::columnTypes($this->container->get(Db::class), 'data_places_sql'))->toMatchArray([
            'features' => 'TEXT',
            'tags' => 'TEXT',
            'photos' => 'TEXT',
            'brochure' => 'TEXT',
        ]);
    }

    $created = $places->create([
        'name' => 'Sunny Cafe',
        'features' => ['terrace', 'wifi', 'terrace'],
        'tags' => ['  vegan ', 'organic', 'vegan', ''],
        'photos' => ['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg', '/uploads/2026/04/a.jpg'],
        'brochure' => '/uploads/2026/04/menu.pdf',
    ]);

    expect($created['features'])
        ->toBe(['terrace', 'wifi'])
        ->and($created['tags'])
        ->toBe(['vegan', 'organic'])
        ->and($created['photos'])
        ->toBe(['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg'])
        ->and($created['brochure'])
        ->toBe('/uploads/2026/04/menu.pdf');

    // Empty optional list columns hydrate to [] rather than null.
    $minimal = $places->create(['name' => 'Minimal Place']);
    expect($minimal['features'])
        ->toBeArray()
        ->toBeEmpty()
        ->and($minimal['tags'])
        ->toBeArray()
        ->toBeEmpty()
        ->and($minimal['photos'])
        ->toBeArray()
        ->toBeEmpty()
        ->and($minimal['brochure'])
        ->toBeNull();

    // Partial updates preserve untouched list columns.
    $updated = $places->update($created['id'], ['name' => 'Sunny Bistro']);
    expect($updated['name'])
        ->toBe('Sunny Bistro')
        ->and($updated['features'])
        ->toBe(['terrace', 'wifi'])
        ->and($updated['photos'])
        ->toBe(['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg']);

    // Editor metadata exposes column configuration.
    $columnsMeta = array_column(array_map(static fn ($c) => $c->toArray(), $places->table->columns), null, 'name');
    expect($columnsMeta['features']['max'])
        ->toBe(3)
        ->and($columnsMeta['tags']['maxLength'])
        ->toBe(20)
        ->and($columnsMeta['brochure']['extensions'])
        ->toBe(['pdf', 'zip', 'docx']);
})->with([
    'sql table' => ['sql'],
    'document collection' => ['documents'],
]);

it('validates required, max, maxLength, options, file extensions and path traversal', function () {
    $table = new Table(
        label: 'Strict',
        columns: [
            'features' => new MultiSelect('Features', ['wifi' => 'Wi-Fi', 'terrace' => 'Terrace', 'dog' => 'Dog-friendly'], required: true, max: 2),
            'tags' => new Tags('Tags', required: true, max: 2, maxLength: 10),
            'photos' => new Gallery('Photos', required: true, max: 2),
            'attachment' => new File('Attachment', extensions: ['pdf', 'zip'], required: true),
        ],
    );

    // Required checks on empty inputs.
    try {
        $table->check(['features' => [], 'tags' => [], 'photos' => [], 'attachment' => '']);
        $this->fail('Expected validation failure');
    } catch (DataValidationFailed $failure) {
        expect(array_keys($failure->errors))->toBe(['features', 'tags', 'photos', 'attachment']);
    }

    // Invalid option, tag too long, too many photos, disallowed extension.
    try {
        $table->check([
            'features' => ['wifi', 'pool'],
            'tags' => ['short', 'this-tag-is-way-too-long'],
            'photos' => ['/uploads/1.jpg', '/uploads/2.jpg', '/uploads/3.jpg'],
            'attachment' => '/uploads/2026/04/shell.php',
        ]);
        $this->fail('Expected validation failure');
    } catch (DataValidationFailed $failure) {
        expect(array_keys($failure->errors))->toBe(['features', 'tags', 'photos', 'attachment']);
    }

    // Too many multiselect options and too many tags.
    try {
        $table->check([
            'features' => ['wifi', 'terrace', 'dog'],
            'tags' => ['a', 'b', 'c'],
            'photos' => ['/uploads/1.jpg'],
            'attachment' => '/uploads/2026/04/doc.pdf',
        ]);
        $this->fail('Expected validation failure');
    } catch (DataValidationFailed $failure) {
        expect(array_keys($failure->errors))->toBe(['features', 'tags']);
    }

    // Path traversal and unsafe URLs are refused on Gallery and File.
    foreach ([
        '/uploads/2026/04/../../etc/passwd',
        '../secret.pdf',
        '/uploads/%2e%2e/secret.pdf',
        'javascript:alert(1)',
        '//evil.example/a.pdf',
    ] as $unsafe) {
        try {
            $table->check([
                'features' => ['wifi'],
                'tags' => ['ok'],
                'photos' => [$unsafe],
                'attachment' => $unsafe,
            ]);
            $this->fail("Expected {$unsafe} to be rejected");
        } catch (DataValidationFailed $failure) {
            expect(array_keys($failure->errors))->toBe(['photos', 'attachment']);
        }
    }

    // Valid values pass cleanly.
    $clean = $table->check([
        'features' => ['wifi', 'terrace'],
        'tags' => ['vegan', 'bio'],
        'photos' => ['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg'],
        'attachment' => '/uploads/2026/04/guide.PDF',
    ]);
    expect($clean['attachment'])->toBe('/uploads/2026/04/guide.PDF');
});

it('filters records by MultiSelect and Tags on SQL tables, document collections and the data API', function (string $storage) use ($registerPlaces) {
    $name = "filter-places-{$storage}";
    $places = $registerPlaces($this->container, $name, $storage);

    $places->create(['name' => 'Cafe Wifi', 'features' => ['wifi', 'terrace'], 'tags' => ['Vegan', 'coffee']]);
    $places->create(['name' => 'Cafe Free', 'features' => ['free-wifi', 'dog'], 'tags' => ['non-vegan', 'tea']]);
    $places->create(['name' => 'Cafe Both', 'features' => ['wifi', 'dog'], 'tags' => ['vegan', 'brunch']]);

    // MultiSelect matches exact option token ('wifi' must NOT match 'free-wifi').
    expect(array_column($places->filter(['features' => 'wifi'])->get(), 'name'))
        ->toEqualCanonicalizing(['Cafe Wifi', 'Cafe Both'])
        ->and(array_column($places->filter(['features' => 'free-wifi'])->get(), 'name'))
        ->toBe(['Cafe Free'])
        ->and(array_column($places->filter(['features' => ['wifi', 'dog']])->get(), 'name'))
        ->toBe(['Cafe Both']);

    // Tags matches case-insensitively and does NOT match partial substring ('vegan' vs 'non-vegan').
    expect(array_column($places->filter(['tags' => 'vegan'])->get(), 'name'))
        ->toEqualCanonicalizing(['Cafe Wifi', 'Cafe Both'])
        ->and(array_column($places->filter(['tags' => 'brunch'])->get(), 'name'))
        ->toBe(['Cafe Both']);

    // Works through the editor Data API as well.
    $this->actingAsEditor();
    $response = $this->http->get('/_lapis/api/data/records', ['table' => $name, 'filter' => ['features' => 'terrace']])->assertOk()->body;
    expect($response['pagination']['total_items'])
        ->toBe(1)
        ->and($response['data'][0]['name'])
        ->toBe('Cafe Wifi')
        ->and($response['data'][0]['features'])
        ->toBe(['wifi', 'terrace']);
})->with([
    'sql table' => ['sql'],
    'document collection' => ['documents'],
]);

it('tracks Gallery and File paths in MediaReferences and rewrites them on replace', function (string $storage) use ($registerPlaces) {
    $name = "media-places-{$storage}";
    $places = $registerPlaces($this->container, $name, $storage);

    $photoA = '/uploads/2026/04/gallery-a.jpg';
    $photoB = '/uploads/2026/04/gallery-b.jpg';
    $brochure = '/uploads/2026/04/brochure.pdf';
    $unused = '/uploads/2026/04/unused.jpg';

    $record = $places->create([
        'name' => 'Harbor Lounge',
        'photos' => [$photoA, $photoB],
        'brochure' => $brochure,
    ]);

    $refs = $this->container->get(MediaReferences::class);

    expect($refs->of($photoA))
        ->toHaveCount(1)
        ->and($refs->of($photoB))
        ->toHaveCount(1)
        ->and($refs->of($brochure))
        ->toHaveCount(1)
        ->and($refs->of($unused))
        ->toBeEmpty();

    // Rewriting a gallery image or attachment updates the stored value cleanly.
    $refs->rewrite($photoB, '/uploads/2026/04/gallery-b.webp');
    $refs->rewrite($brochure, '/uploads/2026/04/brochure-v2.pdf');

    $reloaded = $places->find($record['id']);
    expect($reloaded['photos'])
        ->toBe([$photoA, '/uploads/2026/04/gallery-b.webp'])
        ->and($reloaded['brochure'])
        ->toBe('/uploads/2026/04/brochure-v2.pdf');
})->with([
    'sql table' => ['sql'],
    'document collection' => ['documents'],
]);

it('round-trips MultiSelect, Tags, Gallery and File columns through CSV export and import', function () use ($registerPlaces) {
    $places = $registerPlaces($this->container, name: 'csv-places');

    $places->create([
        'name' => 'Plain Place',
        'features' => ['wifi', 'terrace'],
        'tags' => ['vegan', 'organic'],
        'photos' => ['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg'],
        'brochure' => '/uploads/2026/04/menu.pdf',
    ]);
    $places->create([
        'name' => 'Comma Tag Place',
        'features' => ['dog'],
        'tags' => ['rock, pop', 'jazz'],
        'photos' => [],
        'brochure' => null,
    ]);

    $csv = $places->exportCsv();

    expect($csv)
        ->toContain('wifi, terrace')
        ->toContain('vegan, organic')
        ->toContain('/uploads/2026/04/a.jpg, /uploads/2026/04/b.jpg')
        ->toContain('/uploads/2026/04/menu.pdf');

    // Delete existing rows and re-import the exported CSV.
    foreach ($places->get() as $row) {
        $places->delete($row['id']);
    }

    $result = $places->importCsv($csv);
    expect($result['imported'])->toBe(2)->and($result['errors'])->toBeEmpty();

    $reimported = array_column($places->get(), null, 'name');
    expect($reimported['Plain Place']['features'])
        ->toBe(['wifi', 'terrace'])
        ->and($reimported['Plain Place']['tags'])
        ->toBe(['vegan', 'organic'])
        ->and($reimported['Plain Place']['photos'])
        ->toBe(['/uploads/2026/04/a.jpg', '/uploads/2026/04/b.jpg'])
        ->and($reimported['Plain Place']['brochure'])
        ->toBe('/uploads/2026/04/menu.pdf')
        ->and($reimported['Comma Tag Place']['tags'])
        ->toBe(['rock, pop', 'jazz'])
        ->and($reimported['Comma Tag Place']['photos'])
        ->toBeArray()
        ->toBeEmpty()
        ->and($reimported['Comma Tag Place']['brochure'])
        ->toBeNull();
});
