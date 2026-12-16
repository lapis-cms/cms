<?php

declare(strict_types=1);

use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\LapisConfig;

use function Tempest\Container\get;

/** Saves and publishes the body of a page. */
$publishBody = static function (Page $page, string $html): void {
    get(BlockRepository::class)->saveDraft($page->scope(), 'body', 'richtext', $html);
    get(BlockRepository::class)->publish([$page->scope()]);
};

/** Moves the clock of a page's last publish (the database stores seconds, so tests set it by hand). */
$setPublishedAt = static function (Page $page, int $seconds): void {
    $at = gmdate('Y-m-d H:i:s', $seconds);
    get(Db::class)->run('UPDATE pages SET published_at = ?, created_at = ? WHERE id = ?', [$at, $at, $page->id]);
    get(Db::class)->run('UPDATE revisions SET created_at = ? WHERE scope = ?', [$at, $page->scope()]);
};

/** Two linked pages, Hungarian (the default language) and English, both published at the same moment. */
$linkedPair = static function () use ($publishBody, $setPublishedAt): array {
    $config = get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = get(PageRepository::class);
    $hu = $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'about');
    $en = $pages->create('about', 'About', status: 'published', locale: 'en', translationGroup: 'about');

    foreach ([$hu, $en] as $page) {
        $publishBody($page, html: "<p>{$page->title}</p>");
        $setPublishedAt($page, seconds: 1_000);
    }

    return [$hu, $en];
};

/**
 * @param list<array<string, mixed>> $items
 *
 * @return array<int, array<string, mixed>> the stored pages by id
 */
$byId = static fn (array $items): array => array_column(array_filter($items, static fn (array $item): bool => $item['exists']), null, 'id');

it('does not flag a translation published together with its source', function () use ($linkedPair, $byId) {
    $this->actingAsEditor();
    [$hu, $en] = $linkedPair();

    $list = $byId($this->http->get('/_lapis/api/pages?locale=all')->assertOk()->body['items']);

    expect($list[$en->id]['stale'])->toBeFalse()->and($list[$hu->id]['stale'])->toBeFalse();
});

it('flags a translation when the default language page is published again, and clears it on publish', function () use ($linkedPair, $byId, $publishBody, $setPublishedAt) {
    $this->actingAsEditor();
    [$hu, $en] = $linkedPair();

    $publishBody($hu, html: '<p>Új szöveg</p>');
    $setPublishedAt($hu, seconds: 2_000);

    $list = $byId($this->http->get('/_lapis/api/pages?locale=all')->assertOk()->body['items']);
    expect($list[$en->id]['stale'])
        ->toBeTrue()
        ->and($list[$en->id]['source_updated_at'])
        ->toBe(2_000)
        ->and($list[$hu->id]['stale'])
        ->toBeFalse()
        ->and($list[$hu->id]['source_updated_at'])
        ->toBeNull();

    $publishBody($en, html: '<p>New text</p>');
    $setPublishedAt($en, seconds: 3_000);

    $list = $byId($this->http->get('/_lapis/api/pages?locale=all')->assertOk()->body['items']);
    expect($list[$en->id]['stale'])->toBeFalse();
});

it('lists only outdated translations with ?stale=1', function () use ($linkedPair, $byId, $setPublishedAt) {
    $this->actingAsEditor();
    [$hu, $en] = $linkedPair();
    get(PageRepository::class)->create('kapcsolat', 'Kapcsolat', status: 'published', locale: 'hu');

    expect($this->http->get('/_lapis/api/pages?locale=all&stale=1')->assertOk()->body['items'])->toBeEmpty();

    $setPublishedAt($hu, seconds: 2_000);
    $stale = $this->http->get('/_lapis/api/pages?locale=all&stale=1')->assertOk()->body['items'];

    expect(array_keys($byId($stale)))->toBe([$en->id]);
});

it('marks the outdated translation in the editor state of the page', function () use ($linkedPair, $setPublishedAt) {
    $this->actingAsEditor();
    [$hu] = $linkedPair();
    $setPublishedAt($hu, seconds: 2_000);
    get(LapisConfig::class)->linkTranslations = true;

    $state = $this->editorState('/rolunk');

    expect($state['translations']['en']['stale'])->toBeTrue()->and($state['translations']['hu']['stale'])->toBeFalse();
});

it('never flags anything on a single-language site', function () use ($byId, $publishBody) {
    $this->actingAsEditor();
    $config = get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = [];
    $page = get(PageRepository::class)->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'about');
    $publishBody($page, html: '<p>Szöveg</p>');

    $items = $this->http->get('/_lapis/api/pages')->assertOk()->body['items'];
    $stale = $this->http->get('/_lapis/api/pages?stale=1')->assertOk()->body['items'];

    expect($byId($items)[$page->id]['stale'])->toBeFalse()->and($stale)->toBeEmpty();
    expect(get(PageRepository::class)->staleness())->toBeEmpty();
});
