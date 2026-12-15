<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Content\BlockRepository;
use Lapis\LapisConfig;
use Tempest\Http\Status;

/*
 * Two editors on one page: each tab sends a presence heartbeat and sees who
 * else is there; a block save carries the version the editor loaded, so a
 * save over someone else's newer one is refused (409) unless forced.
 */

beforeEach(function () {
    $this->clock('2026-12-15 10:00:00');
    $auth = $this->container->get(Auth::class);
    $auth->createUser('anna@example.com', 'anna-secret-1', 'Anna');
    $auth->createUser('bela@example.com', 'bela-secret-1', 'Bela');
});

it('shows the other editors on the same page, not the tab asking', function () {
    $this->actingAsEditor('anna@example.com');
    expect($this->api()->presence('/about', 'en', 'anna-tab-1')->assertOk()->body['editors'])->toBeEmpty();

    $this->actingAsEditor('bela@example.com');
    expect($this->api()->presence('/about', 'en', 'bela-tab-1')->body['editors'])->toBe([['name' => 'Anna', 'you' => false]]);

    $this->actingAsEditor('anna@example.com');
    expect($this->api()->presence('/about', 'en', 'anna-tab-1')->body['editors'])->toBe([['name' => 'Bela', 'you' => false]]);
});

it('shows your own other tabs as you, once', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->presence('/about', 'en', 'anna-tab-1');
    $this->api()->presence('/about', 'en', 'anna-tab-2');

    expect($this->api()->presence('/about', 'en', 'anna-tab-3')->body['editors'])->toBe([['name' => 'Anna', 'you' => true]]);
});

it('forgets a tab not heard from for 45 seconds', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->presence('/about', 'en', 'anna-tab-1');

    $this->actingAsEditor('bela@example.com');
    $this->clock('2026-12-15 10:00:45');
    expect($this->api()->presence('/about', 'en', 'bela-tab-1')->body['editors'])->toHaveCount(1);

    $this->clock('2026-12-15 10:00:46');
    expect($this->api()->presence('/about', 'en', 'bela-tab-1')->body['editors'])->toBeEmpty();
});

it('keeps pages and languages apart', function () {
    $this->container->get(LapisConfig::class)->locales = ['en' => 'English', 'hu' => 'Magyar'];

    $this->actingAsEditor('anna@example.com');
    $this->api()->presence('/about', 'en', 'anna-tab-1')->assertOk();

    $this->actingAsEditor('bela@example.com');
    expect($this->api()->presence('/hu/about', 'hu', 'bela-tab-1')->assertOk()->body['editors'])
        ->toBeEmpty()
        ->and($this->api()->presence('/about', 'hu', 'bela-tab-1')->body['editors'])
        ->toBeEmpty()
        ->and($this->api()->presence('/contact', 'en', 'bela-tab-1')->body['editors'])
        ->toBeEmpty()
        ->and($this->api()->presence('/about', 'en', 'bela-tab-1')->body['editors'])
        ->toHaveCount(1);
});

it('drops a tab that leaves at once', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->presence('/about', 'en', 'anna-tab-1');
    $this->api()->leavePresence('anna-tab-1')->assertOk();

    $this->actingAsEditor('bela@example.com');
    expect($this->api()->presence('/about', 'en', 'bela-tab-1')->body['editors'])->toBeEmpty();
});

it('wants a signed-in editor, the editor token and a valid page and tab', function () {
    $body = ['path' => '/about', 'locale' => 'en', 'tab_id' => 'anna-tab-1'];
    $this->api()->post('presence', $body, withToken: false)->assertStatus(Status::UNAUTHORIZED);

    $this->actingAsEditor('anna@example.com');
    $this->api()->post('presence', $body, withToken: false)->assertStatus(Status::FORBIDDEN);
    $this->http->delete('/_lapis/api/presence?tab_id=anna-tab-1')->assertStatus(Status::FORBIDDEN);
    $this->api()->presence('about', 'en', 'anna-tab-1')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->presence('/about', 'xx', 'anna-tab-1')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->presence('/about', 'en', '<script>')->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('saves a block when the version matches, and counts it up', function () {
    $this->actingAsEditor('anna@example.com');

    $first = $this->api()->saveBlock('global', 'footer_note', 'One', expectedVersion: 0)->assertOk();
    $second = $this->api()->saveBlock('global', 'footer_note', 'Two', expectedVersion: 1)->assertOk();

    expect($first->body['version'])
        ->toBe(1)
        ->and($second->body['version'])
        ->toBe(2)
        ->and($this->container->get(BlockRepository::class)->value('global', 'footer_note', draft: true))
        ->toBe('Two');
});

it('refuses a save over a newer version, with what is stored now', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->saveBlock('global', 'footer_note', 'Anna’s', expectedVersion: 0)->assertOk();

    $this->actingAsEditor('bela@example.com');
    $stale = $this->api()->saveBlock('global', 'footer_note', 'Bela’s', expectedVersion: 0)->assertStatus(Status::CONFLICT);

    expect($stale->body)
        ->toMatchArray([
            'ok' => false,
            'conflict' => true,
            'current_value' => 'Anna’s',
            'current_version' => 1,
            'updated_by' => 'Anna',
            'updated_at' => '2026-12-15 10:00:00',
        ])
        ->and($this->container->get(BlockRepository::class)->value('global', 'footer_note', draft: true))
        ->toBe('Anna’s');
});

it('saves over a newer version when forced', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->saveBlock('global', 'footer_note', 'Anna’s', expectedVersion: 0)->assertOk();

    $this->actingAsEditor('bela@example.com');
    $forced = $this->api()->post('block', ['scope' => 'global', 'name' => 'footer_note', 'type' => 'text', 'value' => 'Bela’s', 'expected_version' => 0, 'force' => true]);

    expect($forced->assertOk()->body['version'])
        ->toBe(2)
        ->and($this->container->get(BlockRepository::class)->value('global', 'footer_note', draft: true))
        ->toBe('Bela’s');
});

it('saves without a version as before; a discard is a change too', function () {
    $this->actingAsEditor('anna@example.com');
    $this->api()->saveBlock('global', 'footer_note', 'No version')->assertOk();
    $this->api()->discard()->assertOk();

    $this->api()->saveBlock('global', 'footer_note', 'Stale', expectedVersion: 1)->assertStatus(Status::CONFLICT);
});

it('gives the editor each block\'s version', function () {
    $this->page('', 'Home')->withDrafts(['title' => 'Draft']);
    $this->actingAsEditor('anna@example.com');

    expect((string) $this->visit('/')->assertOk()->body)->toMatch('/data-lapis-block="title"[^>]*data-lapis-version="1"/');
});
