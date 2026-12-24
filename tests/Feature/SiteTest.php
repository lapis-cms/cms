<?php

declare(strict_types=1);

use Lapis\Assets\AssetMapper;
use Lapis\Assets\ImportMap;
use Lapis\View\Cms;

use function Lapis\setting;

it('saves settings through the API and shows them', function () {
    $this->actingAsEditor();

    $this->api()->saveSettings(['site_name' => '  New name  ', 'newsletter' => '1', 'unknown' => 'x'])->assertOk();
    $this->asGuest();

    $this->assertSeeText($this->visit('/contact'), 'New name');
    expect(setting('newsletter'))->toBeTrue()->and(setting('unknown'))->toBeNull();
});

it('caches pages for guests and clears the cache on publish', function () {
    $this->visit('/contact')->assertOk();
    $this->assertCached('contact');

    $cached = $this->visit('/contact');
    $this->assertHeaderContains($cached, 'X-Lapis-Cache', 'hit');
    $this->assertHeaderContains($cached, 'Vary', 'HX-Request');

    $this->actingAsEditor();
    $this->api()->saveBlock('path:contact', 'title', 'Friss');
    $this->api()->publish();

    $this->assertNotCached('contact');
});

it('never caches editor views, query strings or htmx fragments', function () {
    $this->visit('/', query: ['q' => 'x']);
    $this->htmx('/blog', target: 'posts');
    $this->assertNotCached('')->assertNotCached('blog');

    $this->actingAsEditor();
    $this->visit('/contact');
    $this->assertNotCached('contact');
});

it('versions asset urls by content hash', function () {
    $url = $this->container->get(AssetMapper::class)->url('js/app.js');

    expect($url)->toMatch('#^/assets/js/app-[0-9a-f]{8}\.js$#');
    $this->assertHeaderContains($this->http->get($url)->assertOk(), 'Cache-Control', 'immutable');
});

it('rewrites relative css urls to versioned urls', function () {
    $css = $this->container->get(AssetMapper::class)->contents('css/app.css');

    expect($css)
        ->toMatch('#url\("/assets/fonts/t-[0-9a-f]{8}\.woff2"\)#')
        ->toContain('url("data:image/png;base64,AA")')
        ->toContain('url(/abs.png)')
        ->toContain('url(../missing.png)');
});

it('maps unversioned module urls in the import map', function () {
    $imports = $this->container->get(ImportMap::class)->imports();

    expect($imports['app'])->toMatch('#^/assets/js/app-[0-9a-f]{8}\.js$#')->and($imports['/assets/js/menu.js'])->toMatch('#^/assets/js/menu-[0-9a-f]{8}\.js$#');
});

it('does not serve files outside /assets and /uploads', function (string $url) {
    $this->http->get($url)->assertNotFound();
})->with(['/assets/../lapis.config.php', '/uploads/../content/lapis.sqlite', '/assets/nincs.js']);

it('duplicates a page with its content, hidden', function () {
    $this->actingAsEditor();
    $page = $this
        ->page('blog/first', 'First', type: 'post')
        ->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Content</p>']])
        ->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Draft</p>']])
        ->page;

    $copy = $this->api()->post('page/duplicate', ['id' => $page->id])->assertOk()->body['page'];
    $again = $this->api()->post('page/duplicate', ['id' => $page->id])->assertOk()->body['page'];

    expect($copy->path)
        ->toBe('blog/first-copy')
        ->and($again->path)
        ->toBe('blog/first-copy-2')
        ->and($copy->title)
        ->toBe('First (copy)')
        ->and($copy->status)
        ->toBe('draft')
        ->and($copy->type)
        ->toBe('post');
    $this->assertBlock('blog/first-copy', 'body', '<p>Content</p>')
        ->assertDraft('blog/first-copy', 'body', '<p>Draft</p>');

    // Duplicating the home page (empty path) twice gives copy, then copy-2.
    $home = $this->page('', 'Home')->page;
    $homeCopy = $this->api()->post('page/duplicate', ['id' => $home->id])->assertOk()->body['page'];
    $homeCopy2 = $this->api()->post('page/duplicate', ['id' => $home->id])->assertOk()->body['page'];
    expect($homeCopy->path)->toBe('copy')->and($homeCopy2->path)->toBe('copy-2');
});

it('builds the menu from pages marked for it, in their order', function () {
    $this->settings(['menu' => [['label' => 'From a setting', 'url' => '/x']]]);
    $cms = fn () => $this->container->get(Cms::class);

    expect(array_column($cms()->menu(), 'label'))->toBe(['From a setting']);

    $a = $this->page('about-us', 'About us')->with(['meta' => ['in_menu' => true]])->page;
    $b = $this->page('prices', 'Prices')->with(['meta' => ['in_menu' => true, 'menu_label' => 'Price list']])->page;
    $this->page('hidden', 'Hidden', status: 'draft')->with(['meta' => ['in_menu' => true]]);
    $this->page('nincs-in-menu', 'Nincs');

    $this->actingAsEditor();
    $this
        ->api()
        ->post('pages/reorder', ['ids' => [$b->id, $a->id]])
        ->assertOk();
    $this->asGuest();

    expect(array_column($cms()->menu(), 'label'))->toBe(['Price list', 'About us']);
});

it('marks only links to the current page as active, not anchors or other sites', function () {
    $this->settings([
        'menu' => [
            ['label' => 'Home', 'url' => '/'],
            ['label' => 'About', 'url' => '/#about'],
            ['label' => 'Social', 'url' => 'https://social.example/'],
            ['label' => 'Contact', 'url' => '/contact'],
        ],
    ]);

    $home = $this->visit('/')->assertOk();
    $home->assertSee('<a href="/" aria-current="page">Home</a>');
    $home->assertNotSee('aria-current="page">About');
    $home->assertNotSee('aria-current="page">Social');

    $contact = $this->visit('/contact')->assertOk();
    $contact->assertSee('aria-current="page">Contact');
    $contact->assertNotSee('aria-current="page">Home');
});

it('keeps $page read-only; with() gives a changed copy', function () {
    $page = $this->page('about-us', 'About us')->page;
    $copy = $page->with(title: 'Other');

    expect($copy->title)
        ->toBe('Other')
        ->and($page->title)
        ->toBe('About us')
        ->and($copy->id)
        ->toBe($page->id)
        ->and(fn () => $page->title = 'Changed')
        ->toThrow(Error::class);
});

it('renders a valid import map on a site without scripts (an empty list would be an error in the browser)', function () {
    $paths = new Lapis\Paths(sys_get_temp_dir() . '/lapis-no-scripts-' . getmypid());
    $map = new Lapis\Assets\ImportMap($paths, new Lapis\Assets\AssetMapper($paths));

    expect($map->render())->toContain('"imports": {}');
});

it('renders the built-in components the way a site layout uses them', function () {
    // Every real layout has <x-seo /> and <x-importmap /> in its head; a broken
    // component would break every page of every site.
    $html = (string) $this->visit('/')->assertOk()->body;

    expect($html)
        ->toContain('<script type="importmap">')
        ->toContain('<script type="module">import "app";</script>')
        ->toContain('<link rel="canonical"')
        ->toContain('application/ld+json');
});
