<?php

declare(strict_types=1);

it('serves static pages without a record', function () {
    $this
        ->assertRouteResolves('', 'index.php')
        ->assertRouteResolves('contact', 'contact.php')
        ->assertRouteResolves('blog', 'blog/index.php');
});

it('needs a page record for dynamic routes', function () {
    $this->assertRouteMissing('blog/no-such-page');

    $this->page('blog/first', 'First');

    $this->assertRouteResolves('blog/first', 'blog/[slug].php');
});

it('picks the type variant for typed pages', function () {
    $this->page('blog/post', 'Post', type: 'post');

    $this->assertRouteResolves('blog/post', 'blog/[slug].post.php');
});

it('matches catch-all routes at any depth', function () {
    $this->page('docs/a/b/c', 'Deep');

    $this->assertRouteResolves('docs/a/b/c', 'docs/[...path].php');
});

it('renders records without a route through _types', function () {
    $this->page('campaign', 'Campaign', type: 'landing');

    $this->assertRouteResolves('campaign', '_types/landing.php');
    $this->assertSeeText($this->visit('/campaign')->assertOk(), 'Campaign');
});

it('never routes underscore files', function () {
    $this->assertRouteMissing('_partials/secret')->assertRouteMissing('_404');
});

it('hides unpublished pages from guests but not from editors', function () {
    $this->page('blog/titkos', 'Titkos', status: 'draft');

    $this->assertRouteMissing('blog/titkos');
    $this->visit('/blog/titkos')->assertNotFound();

    $this->actingAsEditor();

    $this->assertSeeText($this->visit('/blog/titkos')->assertOk(), 'Titkos');
});

it('renders the 404 template', function () {
    $response = $this->visit('/no/such/page')->assertNotFound();

    $this->assertSeeText($response, 'No such page');
});

it('redirects trailing slashes to the canonical url', function () {
    $this->visit('/contact/')->assertRedirect('/contact');
    $this->visit('/contact/', ['utm' => '1'])->assertRedirect('/contact?utm=1');
});

it('does not add a second doctype when a template has leading whitespace', function () {
    $file = $this->paths->cache('leading-ws-test.view.php');
    file_put_contents($file, str_repeat("\n", times: 25) . "<!doctype html>\n<html><head><title>WS</title></head><body><p>ok</p></body></html>");

    try {
        $renderer = $this->container->get(Lapis\View\PageRenderer::class);
        $html = $renderer->render(new Lapis\Routing\ResolvedPage(Lapis\Content\Page::virtual('ws', 'WS'), $file));
        expect(substr_count(strtolower($html), needle: '<!doctype'))->toBe(1);
    } finally {
        $exists = is_file($file);
        if ($exists) {
            unlink($file);
        }
    }
});

it('makes setup block variables available in the layout slot', function () {
    $this->assertSeeText($this->visit('/')->assertOk(), 'Hello from the setup block');
});

it('returns only the fragment to htmx', function () {
    foreach (['First', 'Second', 'Third'] as $title) {
        $this->page("blog/{$title}", $title, type: 'post');
    }

    $full = $this->visit('/blog');
    $fragment = $this->htmx('/blog', target: 'posts', query: ['offset' => 2]);

    expect($full->body)->toContain('<html');
    expect($fragment->body)->not->toContain('<html');
    expect(substr_count((string) $fragment->body, needle: '<li'))->toBe(1);
});

it('tells pages from route files in the editor page list', function () {
    $this->actingAsEditor();
    $items = array_column($this->http->get('/_lapis/api/pages')->assertOk()->body['items'], null, 'path');

    expect($items['feed.xml']['endpoint'])->toBeTrue()->and($items['contact']['endpoint'])->toBeFalse();
});

it('parses setup blocks with closing tags inside strings and group use statements', function () {
    $file = $this->paths->cache('tokenize-setup-test.view.php');
    file_put_contents(
        $file,
        data: <<<'PHP'
        <?php
        use Lapis\Support\{Html, SafeUrl};
        $marker = '?>';
        $closure = static function () use ($marker): string {
            return $marker;
        };
        ?>
        <div>{!! Html::e($closure()) !!} {{ SafeUrl::normalize('/ok') }}</div>
        PHP,
    );

    try {
        $renderer = $this->container->get(Lapis\View\PageRenderer::class);
        $html = $renderer->render(new Lapis\Routing\ResolvedPage(Lapis\Content\Page::virtual('tok', 'Tok'), $file));
        expect($html)->toContain('<div>?&gt; /ok</div>');
    } finally {
        $exists = is_file($file);
        if ($exists) {
            unlink($file);
        }
    }
});
