<?php

declare(strict_types=1);

use Tempest\Http\Status;

it('does not show the editor to guests', function () {
    $this->assertDontSeeEditor($this->visit('/'));
});

it('injects the editor for signed-in editors', function () {
    $this->actingAsEditor();

    $this->assertSeeEditor($this->visit('/'));
});

it('requires a session for every API endpoint', function (string $method, string $endpoint) {
    $response = 'get' === $method
        ? $this->http->get("/_lapis/api/{$endpoint}")
        : $this->http->post("/_lapis/api/{$endpoint}", ['x' => 1], headers: ['Content-Type' => 'application/json']);

    $response->assertStatus(Status::UNAUTHORIZED);
})->with([
    ['post', 'block'],
    ['post', 'publish'],
    ['post', 'discard'],
    ['get',  'pending'],
    ['get',  'revisions'],
    ['post', 'mode'],
    ['post', 'settings'],
    ['get',  'pages'],
    ['get',  'pages/trash'],
    ['post', 'pages'],
    ['post', 'pages/restore'],
    ['post', 'pages/purge'],
    ['post', 'page'],
    ['post', 'page/delete'],
    ['post', 'upload'],
    ['get',  'media'],
    ['get',  'media/item'],
    ['post', 'media/update'],
    ['post', 'media/delete'],
    ['post', 'media/bulk-delete'],
    ['post', 'media/replace'],
    ['get',  'session'],
    ['get',  'seo'],
    ['post', 'redirects'],
    ['post', 'redirects/delete'],
    ['post', 'not-found/dismiss'],
    ['post', 'schedule'],
    ['post', 'preview-link'],
    ['post', 'page/duplicate'],
    ['post', 'pages/reorder'],
    ['get',  'forms'],
    ['get',  'forms/submissions'],
    ['post', 'forms/read'],
    ['post', 'forms/delete'],
    ['get',  'forms/export'],
    ['get',  'forms/contact/submissions/1/file/cv'],
    ['get',  'forms/definitions'],
    ['post', 'forms/definitions'],
    ['post', 'forms/definitions/event-rsvp'],
    ['post', 'forms/definitions/event-rsvp/delete'],
    ['get',  'data'],
    ['get',  'data/records'],
    ['post', 'data/save'],
    ['post', 'data/delete'],
    ['post', 'data/reorder'],
    ['get',  'webhooks'],
    ['post', 'webhooks/1/retry'],
    ['get',  'reviews'],
    ['post', 'reviews/submit'],
    ['post', 'reviews/1/approve'],
    ['post', 'reviews/1/reject'],
]);

it('requires the token for API writes', function (string $endpoint) {
    $this->actingAsEditor();

    $this->api()->post($endpoint, ['x' => 1], withToken: false)->assertStatus(Status::FORBIDDEN);
})->with([
    'block',
    'publish',
    'discard',
    'mode',
    'settings',
    'pages',
    'pages/restore',
    'pages/purge',
    'page',
    'page/delete',
    'upload',
    'media/update',
    'media/delete',
    'media/bulk-delete',
    'media/replace',
    'redirects',
    'redirects/delete',
    'not-found/dismiss',
    'schedule',
    'preview-link',
    'page/duplicate',
    'pages/reorder',
    'forms/read',
    'forms/delete',
    'forms/definitions',
    'forms/definitions/event-rsvp',
    'forms/definitions/event-rsvp/delete',
    'data/save',
    'data/delete',
    'data/reorder',
    'webhooks/1/retry',
    'reviews/submit',
    'reviews/1/approve',
    'reviews/1/reject',
]);

it('blocks cross-site API writes', function () {
    $this->actingAsEditor();

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->http->post('/_lapis/api/publish', [], headers: ['Sec-Fetch-Site' => 'cross-site', 'X-Lapis-Token' => 'x'])->assertStatus(Status::FORBIDDEN);
});

it('sends strict security headers on editor endpoints', function () {
    $response = $this->http->get('/_lapis/login');

    $this
        ->assertHeaderContains($response, 'X-Frame-Options', 'DENY')
        ->assertHeaderContains($response, 'Content-Security-Policy', "frame-ancestors 'none'")
        ->assertHeaderContains($response, 'X-Content-Type-Options', 'nosniff');
});

it('keeps editor pages out of shared caches', function () {
    $this->actingAsEditor();

    $response = $this->visit('/');

    $this->assertHeaderContains($response, 'Cache-Control', 'no-store')->assertHeaderContains($response, 'X-Frame-Options', 'SAMEORIGIN');
});

it('can turn edit mode off', function () {
    $this->actingAsEditor()->withEditMode(false);

    // Still an editor (toolbar visible), but blocks are not editable.
    $response = $this->visit('/');
    $this->assertSeeEditor($response);
    expect((string) $response->body)->not->toContain('data-lapis-block');
});

it('serves versioned editor modules, stylesheets and fonts cleanly and blocks traversal', function () {
    $version = Lapis\View\EditorInjector::version($this->paths);

    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/page.css")->assertOk(), 'Content-Type', 'text/css');
    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/editor.css")->assertOk(), 'Content-Type', 'text/css');
    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/editor.js")->assertOk(), 'Content-Type', 'text/javascript');
    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/core.js")->assertOk(), 'Cache-Control', 'immutable');
    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/panels/seo.js")->assertOk(), 'Content-Type', 'text/javascript');
    $this->assertHeaderContains($this->http->get('/_lapis/fonts/schibsted-grotesk-latin-400-normal.woff2')->assertOk(), 'Content-Type', 'font/woff2');

    $this->http->get("/_lapis/editor/{$version}/../views/login.view.php")->assertNotFound();
    $this->http->get('/_lapis/editor/badver/editor.js')->assertNotFound();
});
