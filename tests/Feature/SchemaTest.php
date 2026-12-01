<?php

declare(strict_types=1);

use Lapis\Database\Db;
use Lapis\Tests\Support\SchemaSnapshot;
use Tempest\Database\Config\DatabaseDialect;

/*
 * What Lapis's migrations make, as the database itself sees it: each table's
 * columns (type, NOT NULL, default, primary key), whether the id counts up by
 * itself, and its indexes (columns, unique; not their names). One file per
 * database, tests/Fixtures/lapis-schema.<sqlite|mysql|pgsql>.json: a change of
 * Lapis's schema changes them, on purpose. Deleting one records it again from
 * the current migrations (run the suite on that database).
 */

it('creates Lapis\'s schema as recorded', function () {
    $db = $this->container->get(Db::class);
    $name = match ($db->dialect()) {
        DatabaseDialect::MYSQL => 'mysql',
        DatabaseDialect::POSTGRESQL => 'pgsql',
        default => 'sqlite',
    };
    $file = dirname(__DIR__) . "/Fixtures/lapis-schema.{$name}.json";
    $schema = SchemaSnapshot::of($db);

    if (! is_file($file)) {
        file_put_contents($file, json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    expect($schema)->toBe(json_decode((string) file_get_contents($file), associative: true));
});
