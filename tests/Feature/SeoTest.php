<?php

declare(strict_types=1);

use Lapis\LapisConfig;
use Lapis\Seo\IndexNow;
use Lapis\Seo\Redirects;
use Lapis\Seo\Seo;
use Lapis\Tests\Helpers;
use Tempest\Http\Status;

it('prints title, description, canonical and Open Graph tags', function () {
    $this->settings(['site_name' => 'Test Ltd.']);
    $this->page('about-us', 'About us')->with(['description' => 'Who we are and what we do.']);

    $html = (string) $this->visit('/about-us')->body;

    expect($html)
        ->toContain('<meta name="description" content="Who we are')
        ->toContain('<link rel="canonical" href="/about-us"')
        ->toContain('property="og:title"')
        ->toContain('property="og:site_name" content="Test Ltd."')
        ->not->toContain('name="robots"');
});

it('builds absolute URLs from BASE_URI only, never from the Host header', function () {
    $this->page('about-us', 'About us');
    $this->page('other', 'Other');

    // Without BASE_URI: relative, whatever the Host header says.
    expect((string) $this->visit('/other', headers: ['Host' => 'evil.example'])->body)->toContain('<link rel="canonical" href="/other"')->not->toContain('evil.example');

    $this->fakeMail('https://example.hu'); // sets BASE_URI for the test
    expect((string) $this->visit('/about-us', headers: ['Host' => 'evil.example'])->body)
        ->toContain('<link rel="canonical" href="https://example.hu/about-us"')
        ->not->toContain('evil.example');
});

it('takes per-page overrides from the page properties', function () {
    $this->actingAsEditor();
    $page = $this->page('prices', 'Prices')->page;

    $this
        ->api()
        ->post('page', [
            'id' => $page->id,
            'changes' => ['meta' => [
                'seo_title' => 'Prices 2026 – Test',
                'og_description' => 'Sharing text',
                'canonical' => '/price-list',
                'noindex' => true,
                'nofollow' => true,
                'evil' => '<script>',
                'image' => 'javascript:alert(1)',
            ]],
        ])
        ->assertOk();

    $this->asGuest();
    $html = html_entity_decode((string) $this->visit('/prices')->body);

    expect($html)
        ->toContain('<title>Prices 2026 – Test</title>')
        ->toContain('content="Sharing text"')
        ->toContain('<link rel="canonical" href="/price-list"')
        ->toContain('<meta name="robots" content="noindex, nofollow"')
        ->not->toContain('javascript:');
});

it('outputs WebSite and Organization JSON-LD on the home page from the settings', function () {
    $this->settings(['site_name' => 'Test Ltd.', 'phone' => '+36 1 234 5678']);

    $types = array_column(Helpers::jsonLd((string) $this->visit('/')->body), '@type');
    $organization = array_values(array_filter(Helpers::jsonLd((string) $this->visit('/')->body), fn ($d) => 'Organization' === $d['@type']))[0];

    expect($types)
        ->toContain('WebSite', 'Organization')
        ->and($organization['name'])
        ->toBe('Test Ltd.')
        ->and($organization['telephone'])
        ->toBe('+36 1 234 5678');
});

it('outputs breadcrumbs on sub pages and BlogPosting for posts', function () {
    $this->page('blog', 'Blog');
    $this->page('blog/first', 'First post', type: 'post');

    $data = Helpers::jsonLd((string) $this->visit('/blog/first')->body);
    $byType = array_column($data, null, '@type');

    expect(array_column($byType['BreadcrumbList']['itemListElement'], 'name'))
        ->toBe(['Test site', 'Blog', 'First post'])
        ->and($byType['BlogPosting']['headline'])
        ->toBe('First post')
        ->and($byType['BlogPosting']['datePublished'])
        ->toEndWith('Z');
});

it('keeps stored titles and missing parents in the right order for deep breadcrumbs', function () {
    $this->page('docs', 'Manual');
    $this->page('docs/getting-started/install', 'Installation');

    $data = Helpers::jsonLd((string) $this->visit('/docs/getting-started/install')->assertOk()->body);
    $byType = array_column($data, null, '@type');

    expect(array_column($byType['BreadcrumbList']['itemListElement'], 'name'))->toBe(['Test site', 'Manual', 'Getting started', 'Installation']);
});

it('makes a sitemap of public pages only', function () {
    $this->page('blog/shown', 'Shown', type: 'post');
    $this->page('blog/hidden', 'Hidden', status: 'draft');
    $this->page('blog/excluded', 'Excluded')->with(['meta' => ['sitemap_exclude' => true]]);
    $this->page('blog/noindex', 'Noindex')->with(['meta' => ['noindex' => true]]);

    $xml = (string) $this->visit('/sitemap.xml')->assertOk()->body;

    expect($xml)
        ->toContain('/blog/shown</loc>')
        ->toContain('/contact</loc>')
        ->not->toContain('hidden')
        ->not->toContain('excluded')
        ->not->toContain('/blog/noindex')
        ->not->toContain('/clients') // BasicAuth
        ->not->toContain('/internal') // RequireEditor
        ->not->toContain('_404');
    expect(simplexml_load_string($xml))->toBeInstanceOf(SimpleXMLElement::class);
});

it('keeps robots.txt closed outside production', function () {
    $this->assertSeeText($this->visit('/robots.txt')->assertOk(), 'Disallow: /');
});

it('redirects the old path of a moved page with 301', function () {
    $this->actingAsEditor();
    $page = $this->page('old-address', 'Old')->page;

    $this
        ->api()
        ->post('page', ['id' => $page->id, 'changes' => ['path' => 'new-address']])
        ->assertOk();
    $this->asGuest();

    $this->visit('/old-address')->assertStatus(Status::MOVED_PERMANENTLY)->assertHeaderContains('Location', '/new-address');
    $this->visit('/old-address', ['utm' => 'x'])->assertHeaderContains('Location', '/new-address?utm=x');
    $this->visit('/new-address')->assertOk();
});

it('collapses redirect chains and never loops', function () {
    $redirects = $this->container->get(Redirects::class);

    $redirects->pageMoved('a', 'b');
    $redirects->pageMoved('b', 'c');
    expect(array_column($redirects->all(), 'to', 'from'))->toEqualCanonicalizing(['/a' => '/c', '/b' => '/c']);

    // Moving back to an old path removes the redirect that started there.
    $redirects->pageMoved('c', 'a');
    $map = array_column($redirects->all(), 'to', 'from');
    expect($map)->not->toHaveKey('/a')->and($map['/c'])->toBe('/a')->and($map['/b'])->toBe('/a');

    // Adding a forward redirect onto an existing source collapses to the final target.
    $redirects->add('/x', '/c');
    expect(array_column($redirects->all(), 'to', 'from')['/x'])->toBe('/a');
});

it('preserves query strings before target fragments and truncates long 404 paths', function () {
    $redirects = $this->container->get(Redirects::class);
    $redirects->add('/promo-old', '/contact#form', 302);

    $this
        ->visit('/promo-old', ['utm' => 'spring'])
        ->assertStatus(Status::FOUND)
        ->assertHeaderContains('Location', '/contact?utm=spring#form');

    $long = '/' . str_repeat('a', times: 300);
    $redirects->recordNotFound($long, null);
    $recorded = $redirects->notFound();

    expect($recorded)
        ->toHaveCount(1)
        ->and(strlen(ltrim($recorded[0]['path'], characters: '/')))
        ->toBe(255);
});

it('manages manual redirects through the API', function () {
    $this->actingAsEditor();

    $this->api()->post('redirects', ['from' => '/old/price-list.html', 'to' => '/contact', 'status' => 302])->assertOk();
    $this->api()->post('redirects', ['from' => '/x', 'to' => 'javascript:alert(1)'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->post('redirects', ['from' => '/x', 'to' => '/x'])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this->asGuest();
    $this->visit('/old/price-list.html')->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/contact');

    $this->actingAsEditor();
    $this->api()->post('redirects/delete', ['from' => '/old/price-list.html'])->assertOk();
    $this->asGuest();
    $this->visit('/old/price-list.html')->assertNotFound();
});

it('logs 404s with a suggestion, and skips bot noise', function () {
    $this->visit('/contactt', headers: ['Referer' => 'https://example.com/links']);
    $this->visit('/contactt');
    $this->visit('/wp-login.php');

    $this->actingAsEditor();
    $notFound = $this->http->get('/_lapis/api/seo')->assertOk()->body['notFound'];

    expect($notFound)->toHaveCount(1)->and($notFound[0])->toMatchArray(['path' => '/contactt', 'hits' => 2, 'referrer' => 'https://example.com/links', 'suggestion' => '/contact']);
});

it('lists duplicate page titles', function () {
    $this->page('one', 'Services');
    $this->page('two', 'services');
    $this->actingAsEditor();

    $duplicates = $this->http->get('/_lapis/api/seo')->body['duplicateTitles'];

    expect($duplicates)->toHaveCount(1)->and($duplicates[0]['count'])->toBe(2);
});

it('generates a sharing image for pages without one', function () {
    $this->settings(['site_name' => 'Test Ltd.']);
    $this->page('services', 'Physiotherapy, manual therapy and posture yoga for adults');

    preg_match('#<meta property="og:image" content="([^"]+)"#', (string) $this->visit('/services')->body, $m);

    expect($m[1] ?? '')
        ->toStartWith('/uploads/_og/')
        ->toEndWith('.png')
        ->and($this->variantSize($m[1]))
        ->toBe([1200, 630]);
});

it('prefers the page\'s own sharing image', function () {
    $file = $this->upload('sharing.jpg', self::image(1600, 1000));
    $this->page('own', 'Own')->with(['meta' => ['image' => $file['url']]]);

    preg_match('#<meta property="og:image" content="([^"]+)"#', (string) $this->visit('/own')->body, $m);

    $this->assertVariant($m[1], 1200, 630);
});

it('pings search engines with the changed pages after publishing, in production only', function () {
    $indexNow = $this->container->get(IndexNow::class);
    $this->page('prices', 'Prices');
    $this->actingAsEditor();

    // Not production: nothing queued.
    $this->api()->saveBlock('path:prices', 'title', 'New prices');
    $this->api()->publish();
    expect($indexNow->queued())->toBeEmpty();

    putenv('ENVIRONMENT=production');
    $_ENV['ENVIRONMENT'] = 'production';
    $this->fakeMail('https://example.hu');
    $http = $this->fakeHttp();
    $indexNow = new IndexNow($this->container->get(Seo::class), $this->paths, $this->container->get(LapisConfig::class), $http);
    $this->container->singleton(IndexNow::class, $indexNow);

    try {
        $this->api()->saveBlock('path:prices', 'title', 'Even newer prices');
        $this->api()->publish();

        expect($indexNow->queued())->toBe(['https://example.hu/prices']);
        expect($indexNow->flush()->status)->toBe(200);
        expect($http->posted[0]['url'])
            ->toBe(IndexNow::ENDPOINT)
            ->and($http->posted[0]['body'])
            ->toMatchArray(['host' => 'example.hu', 'urlList' => ['https://example.hu/prices'], 'keyLocation' => 'https://example.hu/_lapis/indexnow-key.txt']);

        // The key file answers with the same key.
        expect(trim((string) $this->visit('/_lapis/indexnow-key.txt')->assertOk()->body))->toBe($http->posted[0]['body']['key']);
    } finally {
        putenv('ENVIRONMENT=testing');
        $_ENV['ENVIRONMENT'] = 'testing';
    }
});
