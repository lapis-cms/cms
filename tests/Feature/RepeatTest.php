<?php

declare(strict_types=1);

use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\Tests\Helpers;

it('renders the default items from the template data', function () {
    $html = (string) $this->visit('/prices')->assertOk()->body;

    expect(Helpers::priceItems($html))
        ->toBe([
            ['Single session',    '12 000 EUR'],
            ['Pass (5 sessions)', '55 000 EUR'],
        ])
        ->and($html)
        ->toContain('<ul class="price-list">')
        ->not->toContain('<template');
});

it('puts no white space between an item and its content', function () {
    // Tempest starts a component with line breaks: after an icon in li::before they would show as a space.
    expect((string) $this->visit('/prices')->body)->toMatch('/<li\b[^>]*><h3/')->not->toMatch('/<li\b[^>]*>\s|\s<\/li>/');

    $this->actingAsEditor();
    expect((string) $this->visit('/prices')->body)->toMatch('/<template data-lapis-repeat-template\s*><li\b[^>]*><h3/')->not->toMatch('/<li\b[^>]*data-lapis-item[^>]*>\s/');
});

it('marks items and adds a template for new ones in edit mode', function () {
    $this->actingAsEditor();
    $html = (string) $this->visit('/prices')->body;

    expect($html)
        ->toContain('data-lapis-repeat="prices"')
        ->toContain('data-lapis-ids="[&quot;d0&quot;,&quot;d1&quot;]"')
        ->toContain('data-lapis-item="d0"')
        ->toContain('data-lapis-block="prices.d1.price"')
        ->toMatch('#<template data-lapis-repeat-template\s*>\s*<li data-index="2" class="price" data-lapis-item="__new__">#')
        ->toContain('data-lapis-block="prices.__new__.title"');
});

it('adds, edits, reorders and removes items through the API', function () {
    $this->actingAsEditor();
    $this->visit('/prices'); // the page record gets created on first save

    // A new item x1 after d0, d1 removed, then x1 moved first.
    $this->api()->saveBlock('path:prices', 'prices', ['d0', 'd1', 'x1'], 'repeat')->assertOk();
    $scope = "page:{$this->container->get(PageRepository::class)->findByPath('prices')->id}";
    $this->api()->saveBlock($scope, 'prices.x1.title', 'Group class');
    $this->api()->saveBlock($scope, 'prices.x1.price', '4 000 EUR');
    $this->api()->saveBlock($scope, 'prices.d0.price', '13 000 EUR');
    $this->api()->saveBlock($scope, 'prices', ['x1', 'd0'], 'repeat');

    // Guests still see the published (default) list…
    $this->asGuest();
    expect(Helpers::priceItems((string) $this->visit('/prices')->body))
        ->toHaveCount(2)
        ->sequence(
            fn ($item) => $item->toBe(['Single session', '12 000 EUR']),
            fn ($item) => $item->toBe(['Pass (5 sessions)', '55 000 EUR']),
        );

    // …until it is published.
    $this->actingAsEditor();
    $this->api()->publish()->assertOk();
    $this->asGuest();

    expect(Helpers::priceItems((string) $this->visit('/prices')->body))->toBe([
        ['Group class',    '4 000 EUR'],
        ['Single session', '13 000 EUR'],
    ]);
});

it('cleans up the fields of removed items on publish', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:prices', 'prices', ['d0', 'd1'], 'repeat');
    $scope = "page:{$this->container->get(PageRepository::class)->findByPath('prices')->id}";
    $this->api()->saveBlock($scope, 'prices.d1.title', 'To delete');
    $this->api()->publish();

    $this->api()->saveBlock($scope, 'prices', ['d0'], 'repeat');
    $this->api()->publish();

    $names = array_column($this->container->get(Db::class)->all('SELECT name FROM blocks WHERE scope = ?', [$scope]), 'name');
    expect($names)->toContain('prices')->not->toContain('prices.d1.title');
});

it('accepts only item ids as a repeat value', function () {
    $this->actingAsEditor();

    $this->api()->saveBlock('global', 'list', ['ok1', '<script>', 'a.b', 'ok1', 42], 'repeat')->assertOk();

    $this->assertDraft('global', 'list', ['ok1']);
});

it('gives items their own attributes and data', function () {
    $html = (string) $this->visit('/prices')->body;

    expect($html)
        ->toContain('<li data-index="0" class="price featured">')
        ->toContain('<li data-index="1" class="price">')
        ->toContain('<small class="badge">caf&eacute;</small>')
        ->and(substr_count($html, needle: 'class="badge"'))
        ->toBe(1);
});
