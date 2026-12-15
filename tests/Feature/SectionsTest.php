<?php

declare(strict_types=1);

use Lapis\Database\Db;
use Lapis\LapisConfig;
use Lapis\Paths;
use Lapis\Sections\Section;
use Lapis\Sections\SectionRegistry;
use Lapis\SiteCodeWasInvalid;
use Lapis\Tests\Helpers;
use Lapis\View\PageTemplate;

use function Tempest\Support\Filesystem\delete_directory;

/*
 * <x-sections name="body" …> on pages/builder.php: the hero, text and quotes types of
 * the fixture's components/sections/ are allowed (and "gone", which has no template), notice is not;
 * at most 4 sections; a hero (with its own title) and a text by default.
 */

it('discovers the section types in components/sections/, with their definitions', function () {
    $registry = $this->container->get(SectionRegistry::class);

    expect($registry->names())
        ->toBe(['hero', 'notice', 'quotes', 'text'])
        ->and($registry->get('hero'))
        ->toBeInstanceOf(Section::class)
        ->toMatchObject(['name' => 'hero', 'label' => 'Hero', 'description' => 'A big headline with a button', 'category' => 'Intro', 'icon' => '★'])
        ->and($registry->get('quotes')) // a setup block without $section: labelled from its name
        ->toMatchObject(['name' => 'quotes', 'label' => 'Quotes', 'category' => ''])
        ->and($registry->get('missing'))
        ->toBeNull()
        ->and($registry->get('../pages/index'))
        ->toBeNull()
        ->and($registry->allowed(['text', 'gone', 'hero', 'text']))
        ->toBe(['text', 'hero'])
        ->and($registry->allowed(null))
        ->toBe(['hero', 'notice', 'quotes', 'text']);
});

it('labels a section from its file name, skips other files and names that are no slug, and rejects a setup block that returns', function () {
    $root = sys_get_temp_dir() . '/lapis-sections-' . bin2hex(random_bytes(4));
    $dir = "{$root}/components/sections";
    mkdir($dir, recursive: true);
    file_put_contents("{$dir}/x-call-to-action.view.php", data: '<div>Call us</div>');
    file_put_contents("{$dir}/x-Not a slug.view.php", data: '<div>No</div>');
    file_put_contents("{$dir}/hero.php", data: '<div>Not a component</div>');
    file_put_contents("{$dir}/x-odd.view.php", data: "<?php \$section = 'Odd'; ?>\n<div>Odd</div>");
    file_put_contents("{$dir}/x-broken.view.php", data: "<?php return new Lapis\\Sections\\Section('Broken'); ?>\n<div>Broken</div>");
    $paths = new Paths($root, "{$root}/storage");
    $registry = new SectionRegistry($paths, new PageTemplate($paths), $this->container);

    try {
        expect($registry->names())
            ->toBe(['broken', 'call-to-action', 'odd'])
            ->and($registry->get('call-to-action')->label)
            ->toBe('Call to action')
            ->and($registry->get('odd')->label) // $section that is no Section
            ->toBe('Odd')
            ->and(static fn () => $registry->get('broken'))
            ->toThrow(SiteCodeWasInvalid::class, 'components/sections/x-broken.view.php');
    } finally {
        delete_directory($root);
    }
});

it('renders the default sections for visitors, without anything of the editor', function () {
    $html = (string) $this->visit('/builder')->assertOk()->body;

    expect(Helpers::sections($html))
        ->toBe(['hero', 'text'])
        ->and($html)
        ->toContain('<div class="sections"><div class="section"><section class="hero">')
        ->toContain('<h1>Build anything</h1>') // the default's data
        ->toContain('<h2>A heading</h2>') // the section template's own default
        ->toContain('<p class="after">After the sections</p>') // the page goes on after the list
        ->not->toContain('data-lapis')
        ->not->toContain('<template');
});

it('renders a section type on its own as a view component, without <x-sections>', function () {
    $html = (string) $this->visit('/hero-standalone')->assertOk()->body;

    expect($html)
        ->toMatch('#<section class="hero">\s*<h1>A headline that says it all</h1>#')
        ->toContain('<blockquote>Lovely place!</blockquote>') // its setup block's variables
        ->not->toContain('data-lapis');
});

it('leaves the page\'s data to the components after a list outside any layout', function () {
    expect((string) $this->visit('/sections-first')->assertOk()->body)
        ->toContain('<section class="text">')
        ->toContain('<p class="page-title">Sections first</p>');
});

it('marks the sections and adds a template of every allowed type in edit mode', function () {
    $this->actingAsEditor();
    $html = (string) $this->visit('/builder')->body;

    expect($html)
        ->toContain('<div class="sections" data-lapis-sections="body" data-lapis-scope="path:builder" data-lapis-max="4">')
        ->toContain('<div class="section" data-lapis-item="d0" data-lapis-section="hero" data-lapis-label="Hero"><section class="hero">')
        ->toContain('data-lapis-block="body.d0.title"')
        ->toContain('data-lapis-block="body.d1.body"')
        ->toContain(
            '<template data-lapis-section-template="hero" data-lapis-label="Hero" data-lapis-description="A big headline with a button" data-lapis-category="Intro" data-lapis-icon="★">',
        )
        ->toContain('<div class="section" data-lapis-item="__new__" data-lapis-section="hero" data-lapis-label="Hero">')
        ->toContain('data-lapis-block="body.__new__.title"')
        ->toContain('<template data-lapis-section-template="quotes" data-lapis-label="Quotes"')
        // A repeat in a section belongs to the section.
        ->toContain('data-lapis-repeat="body.__new__.quotes"')
        ->toContain('data-lapis-block="body.__new__.quotes.d0.quote"')
        ->not->toContain('data-lapis-section-template="notice"')
        ->not->toContain('data-lapis-section-template="gone"');
});

it('adds, reorders, duplicates, edits and deletes sections through the API, as drafts until published', function () {
    $this->actingAsEditor();

    // A text section x1 added on top (the page record is made on the first save), then its heading.
    $this
        ->api()
        ->saveBlock('path:builder', 'body', [['id' => 'x1', 'type' => 'text'], ['id' => 'd0', 'type' => 'hero'], ['id' => 'd1', 'type' => 'text']], 'sections')
        ->assertOk();
    $scope = Helpers::pageScope($this->container, 'builder');
    $this->api()->saveBlock($scope, 'body.x1.heading', 'Our story')->assertOk();
    // The hero edited, the default text duplicated as x2 (with its fields), then deleted, and x1 moved down.
    $this->api()->saveBlock($scope, 'body.d0.title', 'Welcome aboard');
    $this->api()->saveBlock($scope, 'body.x2.heading', 'Copied heading');
    $this->api()->saveBlock($scope, 'body', [['id' => 'd0', 'type' => 'hero'], ['id' => 'x1', 'type' => 'text'], ['id' => 'x2', 'type' => 'text']], 'sections');

    $this->assertDraft('builder', 'body', [['id' => 'd0', 'type' => 'hero'], ['id' => 'x1', 'type' => 'text'], ['id' => 'x2', 'type' => 'text']]);

    $editor = (string) $this->visit('/builder')->body;
    expect(Helpers::sections($editor))
        ->toBe(['hero', 'text', 'text'])
        ->and($editor)
        ->toContain('data-lapis-draft')
        ->toContain('Welcome aboard')
        ->toContain('Our story');

    // Visitors still see the published (default) list…
    $this->asGuest();
    $guest = (string) $this->visit('/builder')->body;
    expect(Helpers::sections($guest))
        ->toBe(['hero', 'text'])
        ->and($guest)
        ->toContain('<h1>Build anything</h1>');

    // …until it is published.
    $this->actingAsEditor();
    $this->api()->publish()->assertOk();
    $this->asGuest();
    $published = (string) $this->visit('/builder')->body;

    expect(Helpers::sections($published))
        ->toBe(['hero', 'text', 'text'])
        ->and($published)
        ->toContain('<h1>Welcome aboard</h1>')
        ->toMatch('#<h2>Our story</h2>.*<h2>Copied heading</h2>#s');
});

it('keeps a list whose sections were all deleted empty, not back to the defaults', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:builder', 'body', [], 'sections')->assertOk();
    $this->api()->publish();
    $this->asGuest();

    expect((string) $this->visit('/builder')->body)->toContain('<div class="sections"></div>');
});

it('shows only the allowed types that exist, at most max sections, and editors a card for the others', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock(
        'path:builder',
        'body',
        [
            ['id' => 'a1', 'type' => 'hero'],
            ['id' => 'a2', 'type' => 'gone'], // allowed, but there is no components/sections/x-gone.view.php
            ['id' => 'a3', 'type' => 'notice'], // a type, but not allowed here
            ['id' => 'a4', 'type' => 'text'],
            ['id' => 'a5', 'type' => 'text'], // over :max="4"
        ],
        'sections',
    );
    $this->api()->publish();

    $editor = (string) $this->visit('/builder')->body;
    expect($editor)
        ->toContain('data-lapis-item="a2" data-lapis-section="gone" data-lapis-label="gone" data-lapis-missing><div class="lp-section-missing" role="note">')
        ->toContain('This “gone” section is not available on this page any more')
        ->toContain('<button type="button" data-lapis-remove-section>Remove section</button>')
        ->toContain('data-lapis-item="a3" data-lapis-section="notice" data-lapis-label="notice" data-lapis-missing>')
        ->not->toContain('<aside class="notice">')
        ->not->toContain('data-lapis-item="a5"');

    $this->asGuest();
    $guest = (string) $this->visit('/builder')->assertOk()->body;

    expect(Helpers::sections($guest))
        ->toBe(['hero', 'text'])
        ->and($guest)
        ->not->toContain('lp-section-missing')
        ->not->toContain('notice');
});

it('accepts only sections with an item id and a type name as a sections value', function () {
    $this->actingAsEditor();

    $this
        ->api()
        ->saveBlock(
            'global',
            'list',
            [
                ['id' => 'ok1', 'type' => 'hero'],
                ['id' => 'ok1', 'type' => 'text'], // the same id again
                ['id' => '<b>', 'type' => 'hero'],
                ['id' => 'ok2', 'type' => '../hero'],
                ['id' => 'ok3'],
                'ok4',
                ['id' => 'ok5', 'type' => 'text', 'html' => '<script>'],
            ],
            'sections',
        )
        ->assertOk();

    $this->assertDraft('global', 'list', [['id' => 'ok1', 'type' => 'hero'], ['id' => 'ok5', 'type' => 'text']]);
});

it('deletes the fields of removed sections on publish, with the lists inside them', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:builder', 'body', [['id' => 'q1', 'type' => 'quotes'], ['id' => 'd0', 'type' => 'hero']], 'sections');
    $scope = Helpers::pageScope($this->container, 'builder');
    $this->api()->saveBlock($scope, 'body.q1.quotes', ['d0', 'x9'], 'repeat');
    $this->api()->saveBlock($scope, 'body.q1.quotes.x9.quote', 'Five stars');
    $this->api()->saveBlock($scope, 'body.d0.title', 'Kept');
    $this->api()->publish();

    $this->asGuest();
    expect((string) $this->visit('/builder')->body)
        ->toContain('<blockquote>Lovely place!</blockquote>') // the repeat's default item, from the section's setup block
        ->toContain('<blockquote>Five stars</blockquote>');

    $this->actingAsEditor();
    $this->api()->saveBlock($scope, 'body', [['id' => 'd0', 'type' => 'hero']], 'sections');
    $this->api()->publish();

    $names = array_column($this->container->get(Db::class)->all('SELECT name FROM blocks WHERE scope = ?', [$scope]), 'name');
    expect($names)
        ->toContain('body', 'body.d0.title')
        ->not->toContain('body.q1.quotes')
        ->not->toContain('body.q1.quotes.x9.quote');
});

it('brings deleted sections back when the drafts are discarded', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:builder', 'body', [['id' => 'd0', 'type' => 'hero'], ['id' => 'x1', 'type' => 'text']], 'sections');
    $scope = Helpers::pageScope($this->container, 'builder');
    $this->api()->saveBlock($scope, 'body.x1.heading', 'Keep me');
    $this->api()->publish();

    $this->api()->saveBlock($scope, 'body', [['id' => 'd0', 'type' => 'hero']], 'sections');
    expect(Helpers::sections((string) $this->visit('/builder')->body))->toBe(['hero']);

    $this->api()->discard([$scope])->assertOk();

    expect((string) $this->visit('/builder')->body)->toMatch('#<section class="text">\s*<h2 [^>]*>Keep me</h2>#');
});

it('keeps a revision of the section list on every publish', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:builder', 'body', [['id' => 'd0', 'type' => 'hero']], 'sections');
    $this->api()->publish();
    $scope = Helpers::pageScope($this->container, 'builder');
    $this->api()->saveBlock($scope, 'body', [['id' => 'x1', 'type' => 'text'], ['id' => 'd0', 'type' => 'hero']], 'sections');
    $this->api()->publish();

    $revisions = $this->visit('/_lapis/api/revisions', ['scope' => $scope, 'name' => 'body', 'type' => 'sections'])->assertOk()->body['items'];

    expect(array_column($revisions, 'value'))->toBe([
        [['id' => 'x1', 'type' => 'text'], ['id' => 'd0', 'type' => 'hero']],
        [['id' => 'd0', 'type' => 'hero']],
    ]);
});

it('keeps the sections of each language apart', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locales = ['en' => 'English', 'hu' => 'Magyar'];

    $this->actingAsEditor();
    $this
        ->api()
        ->saveBlock('path:builder', 'body', [['id' => 'e1', 'type' => 'text']], 'sections')
        ->assertOk();
    $this
        ->api()
        ->saveBlock('path:hu:builder', 'body', [['id' => 'h1', 'type' => 'quotes'], ['id' => 'h2', 'type' => 'hero']], 'sections')
        ->assertOk();
    $this->api()->publish()->assertOk();
    $this->asGuest();

    expect(Helpers::sections((string) $this->visit('/builder')->body))
        ->toBe(['text'])
        ->and(Helpers::sections((string) $this->visit('/hu/builder')->assertOk()->body))
        ->toBe(['quotes', 'hero']);
});
