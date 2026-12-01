<?php

declare(strict_types=1);

use Lapis\Database\Db;

/*
 * Lapis's own tables come from Tempest migrations (Lapis\Database\Migrations),
 * like the site's app/ and the plugins'. A restored backup leaves the
 * migrations table alone: it says what this installation's schema is.
 */

it('restores a backup without turning back the migrations table', function () {
    $this->console->call('backup --name=before-migration --uploads=false')->assertSuccess();

    // A migration that ran after the backup was made.
    $db = $this->container->get(Db::class);
    $db->run("INSERT INTO migrations (name, hash) VALUES ('2026-12-01_after_the_backup', 'x')");

    $this->console->call('backup:restore before-migration --force')->assertSuccess();

    expect($db->value("SELECT COUNT(*) FROM migrations WHERE name = '2026-12-01_after_the_backup'"))->toBe(1);
});

it('refuses a backup made with migrations this installation does not have', function () {
    $db = $this->container->get(Db::class);
    $db->run("INSERT INTO migrations (name, hash) VALUES ('2099-01-01_from_a_newer_lapis', 'x')");
    $this->console->call('backup --name=newer --uploads=false')->assertSuccess();
    $db->run("DELETE FROM migrations WHERE name = '2099-01-01_from_a_newer_lapis'");

    $this->console->call('backup:restore newer --force')->assertError()->assertContains('newer');
});

it('records Lapis\'s schema as Tempest migrations, which validate', function () {
    $names = array_column($this->container->get(Db::class)->all("SELECT name FROM migrations WHERE name LIKE '0000-00-01_lapis_%' ORDER BY name"), 'name');

    expect($names)->toHaveCount(11)->and($names[0])->toBe('0000-00-01_lapis_01_initial_schema');
    $this->console->call('migrate:validate')->assertSuccess();
});
