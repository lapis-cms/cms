<?php

declare(strict_types=1);

use Lapis\Content\PageRepository;
use Lapis\View\Cms;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;

it('paginates arrays and clamps invalid page numbers via $cms->paginate()', function () {
    $items = ['A', 'B', 'C', 'D', 'E'];

    $this->visit('/paginated?page=2')->assertOk();
    $cms = $this->container->get(Cms::class);

    $page2 = $cms->paginate($items, perPage: 2);
    expect($page2->data)
        ->toBe(['C', 'D'])
        ->and($page2->currentPage)
        ->toBe(2)
        ->and($page2->totalPages)
        ->toBe(3)
        ->and($page2->hasPrevious)
        ->toBeTrue()
        ->and($page2->hasNext)
        ->toBeTrue();

    // Non-numeric, zero, negative, and out-of-range values clamp cleanly.
    expect($cms->paginate($items, perPage: 2, page: 0)->currentPage)
        ->toBe(1)
        ->and($cms->paginate($items, perPage: 2, page: -4)->currentPage)
        ->toBe(1)
        ->and($cms->paginate($items, perPage: 2, page: 99)->currentPage)
        ->toBe(3);

    $this->visit('/paginated?p=3&page=abc')->assertOk();
    expect($cms->paginate($items, perPage: 2)->currentPage)
        ->toBe(1)
        ->and($cms->paginate($items, perPage: 2, param: 'p')->data)
        ->toBe(['E']);
});

it('paginates CMS pages via $cms->paginatePages() respecting drafts', function () {
    $repo = $this->container->get(PageRepository::class);
    $repo->create('news/one', 'One', type: 'post', status: 'published');
    $repo->create('news/two', 'Two', type: 'post', status: 'published');
    $repo->create('news/three', 'Three', type: 'post', status: 'published');
    $repo->create('news/draft', 'Draft', type: 'post', status: 'draft');
    $repo->create('news/note', 'Note', type: 'note', status: 'published');

    $this->asGuest();
    $this->visit('/')->assertOk();
    $cms = $this->container->get(Cms::class);

    $guest = $cms->paginatePages(under: 'news', type: 'post', order: 'path', perPage: 2, page: 2);
    expect($guest->totalItems)
        ->toBe(3)
        ->and($guest->totalPages)
        ->toBe(2)
        ->and(array_map(static fn ($p) => $p->title, $guest->data))
        ->toBe(['Two']);

    $this->actingAsEditor();
    $this->visit('/')->assertOk();
    $editor = $cms->paginatePages(under: 'news', type: 'post', order: 'path', perPage: 2, page: 1);
    expect($editor->totalItems)
        ->toBe(4)
        ->and($editor->totalPages)
        ->toBe(2)
        ->and(array_map(static fn ($p) => $p->title, $editor->data))
        ->toBe(['Draft', 'One']);
});

it('builds clean pagination URLs via $cms->pageUrl()', function () {
    $this->visit('/paginated?q=chair&category=seo&page=2')->assertOk();
    $cms = $this->container->get(Cms::class);

    expect($cms->pageUrl(1))
        ->toBe('/paginated?q=chair&category=seo')
        ->and($cms->pageUrl(3))
        ->toBe('/paginated?q=chair&category=seo&page=3')
        ->and($cms->pageUrl(1, preserve: false))
        ->toBe('/paginated')
        ->and($cms->pageUrl(4, param: 'p', preserve: false))
        ->toBe('/paginated?p=4');
});

it('renders <x-pagination> only for multiple pages and preserves query params', function () {
    // Single page: renders no nav.
    $single = (string) $this->visit('/paginated?count=2&per=2')->assertOk()->body;
    expect($single)
        ->toContain('<li>Item 1</li>')
        ->toContain('<li>Item 2</li>')
        ->not->toContain('lapis-pagination');

    // Page 2 of 3 with extra query parameters and passthrough attributes.
    $page2 = (string) $this->visit('/paginated?count=5&per=2&q=chair&page=2')->assertOk()->body;
    expect($page2)
        ->toContain('<li>Item 3</li>')
        ->toContain('<li>Item 4</li>')
        ->not
        ->toContain('<li>Item 1</li>')
        ->toContain('<nav class="lapis-pagination custom-pager" aria-label="Pagination" hx-boost="true">')
        ->toContain('<a class="lapis-pagination-prev" href="/paginated?count=5&amp;per=2&amp;q=chair" rel="prev">Previous</a>')
        ->toContain('<a href="/paginated?count=5&amp;per=2&amp;q=chair&amp;page=2" aria-current="page" aria-label="Page 2">2</a>')
        ->toContain('<a class="lapis-pagination-next" href="/paginated?count=5&amp;per=2&amp;q=chair&amp;page=3" rel="next">Next</a>');

    // Last page disables Next.
    $page3 = (string) $this->visit('/paginated?count=5&per=2&page=3')->assertOk()->body;
    expect($page3)
        ->toContain('<span class="lapis-pagination-next" aria-disabled="true">Next</span>')
        ->toContain('rel="prev"');

    // preserve=0 drops extra query parameters.
    $noPreserve = (string) $this->visit('/paginated?count=5&per=2&preserve=0&q=chair&page=2')->assertOk()->body;
    expect($noPreserve)
        ->toContain('<a class="lapis-pagination-prev" href="/paginated" rel="prev">Previous</a>')
        ->toContain('<a class="lapis-pagination-next" href="/paginated?page=3" rel="next">Next</a>');
});

it('renders ellipses and first/last links when totalPages exceeds maxLinks', function () {
    $html = (string) $this->visit('/paginated?count=20&per=1&max=5&page=10')->assertOk()->body;

    expect($html)
        ->toContain('aria-label="Page 1">1</a>')
        ->toContain('<span class="lapis-pagination-ellipsis" aria-hidden="true">&hellip;</span>')
        ->toContain('aria-label="Page 10">10</a>')
        ->toContain('aria-label="Page 20">20</a>');
});

it('translates <x-pagination> labels to Hungarian', function () {
    $this->container->get(IntlConfig::class)->currentLocale = Locale::HUNGARIAN;

    $html = (string) $this->visit('/paginated?count=5&per=2&page=1')->assertOk()->body;

    expect($html)
        ->toContain('aria-label="Lapozás"')
        ->toContain('<span class="lapis-pagination-prev" aria-disabled="true">Előző</span>')
        ->toContain('aria-label="1. oldal"')
        ->toContain('rel="next">Következő</a>');
});
