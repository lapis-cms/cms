<?php

declare(strict_types=1);

use Lapis\Auth\Role;
use Lapis\View\EditorInjector;

it('renders unpublished drafts cleanly without editor chrome for a signed-in editor on ?_lapis_preview=1', function () {
    $this->page('', 'Home')->withBlocks(['title' => 'Published title'])->withDrafts(['title' => 'Draft headline']);
    $this->globals(['footer_note' => 'Published footer']);
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->api()->saveBlock('global', 'footer_note', 'Draft footer note')->assertOk();

    // Normal request still carries the editor toolbar and editing attributes.
    $normal = $this->visit('/')->assertOk();
    $this->assertSeeEditor($normal)->assertSeeText($normal, 'Draft headline');
    expect((string) $normal->body)
        ->toContain('data-lapis-block="title"')
        ->toContain('editor.js')
        ->toContain('page.css');

    // Clean preview request shows drafts without editor chrome or editing attributes, and preserves session edit mode.
    $preview = $this->visit('/', ['_lapis_preview' => '1'])->assertOk();
    $this
        ->assertDontSeeEditor($preview)
        ->assertSeeText($preview, 'Draft headline')
        ->assertSeeText($preview, 'Draft footer note')
        ->assertDontSeeText($preview, 'Published title')
        ->assertHeaderContains($preview, 'X-Frame-Options', 'SAMEORIGIN')
        ->assertHeaderContains($preview, 'Cache-Control', 'no-store')
        ->assertHeaderContains($preview, 'X-Robots-Tag', 'noindex');
    expect((string) $preview->body)
        ->not->toContain('editor.js')
        ->not->toContain('page.css')
        ->not->toContain('data-lapis-block')
        ->not->toContain('data-lapis-draft');

    // Subsequent normal request still shows the editor (per-request only, session edit mode untouched).
    $after = $this->visit('/')->assertOk();
    $this->assertSeeEditor($after);
    expect((string) $after->body)->toContain('data-lapis-block="title"');
});

it('omits repeat templates and editing attributes in editor responsive preview', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('path:prices', 'prices', ['d0', 'd1'], 'repeat')->assertOk();
    $this->api()->saveBlock('path:prices', 'prices.d0.price', '14 500 EUR')->assertOk();

    $preview = $this->visit('/prices', ['_lapis_preview' => '1'])->assertOk();

    $this->assertDontSeeEditor($preview)->assertSeeText($preview, '14 500 EUR');
    expect((string) $preview->body)
        ->not->toContain('data-lapis-repeat')
        ->not->toContain('data-lapis-item')
        ->not->toContain('<template');
});

it('allows signed-in editors to preview unpublished draft pages cleanly', function () {
    $this->page('upcoming', 'Upcoming Page', status: 'draft')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Sneak peek</p>']]);
    $this->actingAsEditor();

    $preview = $this->visit('/upcoming', ['_lapis_preview' => '1'])->assertOk();

    $this->assertDontSeeEditor($preview)->assertSeeText($preview, 'Sneak peek');
    expect((string) $preview->body)->not->toContain('data-lapis-block');
});

it('shows only published content and hides drafts from anonymous visitors requesting ?_lapis_preview=1', function () {
    $this->page('', 'Home')->withBlocks(['title' => 'Public title'])->withDrafts(['title' => 'Secret draft title']);
    $this->page('secret-draft', 'Secret Draft', status: 'draft')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Private page</p>']]);

    $this->actingAsEditor();
    $this->api()->saveBlock('global', 'footer_note', 'Secret draft footer')->assertOk();
    $this->asGuest();

    $response = $this->visit('/', ['_lapis_preview' => '1'])->assertOk();

    $this
        ->assertDontSeeEditor($response)
        ->assertSeeText($response, 'Public title')
        ->assertDontSeeText($response, 'Secret draft title')
        ->assertDontSeeText($response, 'Secret draft footer');
    expect((string) $response->body)->not->toContain('data-lapis-block');

    $this->visit('/secret-draft', ['_lapis_preview' => '1'])->assertNotFound();
});

it('serves the responsive preview editor module as a versioned asset', function () {
    $version = EditorInjector::version($this->paths);

    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/preview.js")->assertOk(), 'Content-Type', 'text/javascript');
});
