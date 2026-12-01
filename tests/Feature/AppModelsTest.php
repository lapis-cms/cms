<?php

declare(strict_types=1);

use App\Models\Booking;
use Lapis\Database\Db;
use Tempest\Http\Status;

/*
 * The "A" way of custom data: Tempest models and migrations in the site's
 * app/ folder (App\ namespace, loaded by Lapis without a composer.json).
 */

it('runs the site\'s Tempest migrations on boot', function () {
    $tables = $this->container->get(Db::class)->tables();

    expect($tables)
        ->toContain('bookings', 'migrations')
        ->and($this->container->get(Db::class)->value("SELECT value FROM lapis_meta WHERE \"key\" = 'migrations'"))
        ->not->toBeNull();
});

it('uses a Tempest model behind a page', function () {
    Booking::create(name: 'Anna', day: '2026-12-01', people: 2);

    $this->http->post('/bookings', ['name' => 'Bella', 'day' => '2026-11-30'])->assertRedirect('/bookings');
    $this->http->post('/bookings', ['name' => 'Bella', 'day' => 'tomorrow'])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    expect(Booking::count()->execute())->toBe(2);

    $response = $this->visit('/bookings')->assertOk();
    $this->assertSeeText($response, '2026-11-30: Bella (1 people)');
    $this->assertSeeText($response, '2026-12-01: Anna (2 people)');
});

it('has no migrate:fresh, which would drop Lapis\'s own tables', function () {
    $this->console->call('migrate:fresh')->assertContains('not found');
    expect($this->container->get(Db::class)->tableExists('pages'))->toBeTrue();
});
