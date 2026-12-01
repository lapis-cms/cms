<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Auth\PasswordReset;
use Lapis\Auth\Role;
use Lapis\Http\EditorController;
use Lapis\LapisConfig;
use Lapis\Media\Variants;
use Lapis\Routing\FileRouter;
use Lapis\Seo\Redirects;
use Lapis\Settings\Settings;
use Lapis\View\Cms;
use Tempest\Http\Status;

/*
 * Holes found in a review (2026-11-25): each test is an attack that once worked
 * or could have, and must keep failing.
 */

it('cleans rich text on display, even when it was saved as plain text', function () {
    // An editor (not an admin) saves raw HTML under the name of a richtext block, typed as text:
    // text is not HTML-cleaned on save, and the template shows the block as richtext.
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->api()->saveBlock('path:', 'body', '<p>Hi</p><img src=x onerror="alert(1)"><script>alert(2)</script>', type: 'text')->assertOk();
    $this->api()->publish()->assertOk();
    $this->asGuest();

    $response = $this->visit('/')->assertOk();
    $response->assertSee('<p>Hi</p>');
    $response->assertNotSee('onerror');
    $response->assertNotSee('<script>alert(2)');
});

it('cleans revisions for the type of the block they are shown in', function () {
    $this->actingAsEditor();
    $this->api()->saveBlock('global', 'footer_note', '<img src=x onerror="alert(1)">Old', type: 'text');
    $this->api()->publish();

    $items = $this->http->get('/_lapis/api/revisions', ['scope' => 'global', 'name' => 'footer_note', 'type' => 'richtext'])->assertOk()->body['items'];

    expect(json_encode($items))->not->toContain('onerror')->toContain('Old');
});

it('does not show an image block with an unsafe address', function () {
    $this->page('', 'Home');
    $this->globals(['logo' => ['type' => 'image', 'value' => ['src' => 'javascript:alert(1)', 'alt' => '']]]);

    $this->assertStringNotContainsString('javascript:', $this->container->get(Cms::class)->blockView('logo', 'image', true, [])->open());
});

it('never redirects off the site after signing in', function (string $to) {
    expect(EditorController::safeRedirect($to))->toBe('/');
})->with([
    'protocol relative' => ['//evil.example'],
    'backslash' => ['/\\evil.example'],
    'tab' => ["/\t/evil.example"],
    'line break' => ["/\n/evil.example"],
    'absolute' => ['https://evil.example/'],
]);

it('keeps local redirects after signing in', function () {
    expect(EditorController::safeRedirect('/blog/first?x=1#top'))->toBe('/blog/first?x=1#top');
});

it('refuses unsafe links in settings', function () {
    $settings = $this->container->get(Settings::class);
    $settings->save(['menu' => [['label' => 'Bad', 'url' => 'javascript:alert(1)'], ['label' => 'Good', 'url' => '/contact']]]);

    expect(array_column($settings->get('menu'), 'url'))->toBe([null, '/contact']);
});

it('does not bypass folder middleware with double URL encoding', function () {
    $this->visit('/clients')->assertStatus(Status::UNAUTHORIZED);
    $this->visit('/%2563lients')->assertStatus(Status::NOT_FOUND);
});

it('refuses path traversal in page types', function () {
    $this->actingAsEditor('writer@example.com', Role::Editor);

    $this->api()->post('pages', ['title' => 'Escape', 'path' => 'escape-type', 'type' => '../../lapis.config'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->container->get(FileRouter::class)->templateFor('escape-type', '../../lapis.config'))->toBeNull();
});

it('refuses creating pages on reserved paths via update or block save', function () {
    $this->actingAsEditor('writer@example.com', Role::Editor);

    $this
        ->api()
        ->post('page', ['id' => 0, 'path' => 'uploads/fake', 'changes' => ['title' => 'Fake']])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this
        ->api()
        ->post('page', ['id' => 0, 'path' => 'assets/fake', 'changes' => ['title' => 'Fake']])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->saveBlock('path:_lapis/fake', 'title', 'Fake')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->saveBlock('path:uploads/fake', 'title', 'Fake')->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('requires an API key by default even when Sec-Fetch-Site says same-origin', function () {
    putenv('SHOP_API_KEY=secret-key-0123456789');

    try {
        $this->http->get('/api/orders', headers: ['Sec-Fetch-Site' => 'same-origin'])->assertStatus(Status::UNAUTHORIZED);
        $this->http->get('/api/orders', headers: ['X-Api-Key' => 'secret-key-0123456789'])->assertOk();
    } finally {
        putenv('SHOP_API_KEY');
    }
});

it('never caches a BasicAuth-protected page', function () {
    $this->container->get(LapisConfig::class)->pageCache = true;
    $response = $this->http->get('/clients', headers: ['Authorization' => 'Basic ' . base64_encode('client:secret')])->assertOk();

    $this->assertHeaderContains($response, 'Cache-Control', 'no-store');
    $this->assertNotCached('clients');
});

it('rejects URL-encoded traversal in image variant URLs', function () {
    expect(Variants::relative('/uploads/%2e%2e/%2e%2e/secret.png'))
        ->toBeNull()
        ->and(Variants::relative('/uploads/2026/..%2fsecret.png'))
        ->toBeNull()
        ->and(Variants::relative('/uploads/%5fvariants/2026/a.webp'))
        ->toBeNull()
        ->and(Variants::relative('/uploads/2026/11/ok.png'))
        ->toBe('2026/11/ok.png');
});

it('refuses serving symlinked uploads outside storage/uploads', function () {
    $outside = $this->paths->storage('outside-secret.txt');
    file_put_contents($outside, data: 'top-secret');
    symlink($outside, $this->paths->uploads('escape.txt'));

    $this->visit('/uploads/escape.txt')->assertStatus(Status::NOT_FOUND);
});

it('refuses tar backups containing symlinks', function () {
    $dir = $this->paths->storage('backups');
    $work = $this->paths->storage('tar-work');
    mkdir($dir, permissions: 0o775, recursive: true);
    mkdir("{$work}/uploads", permissions: 0o775, recursive: true);
    file_put_contents("{$work}/database.json", json_encode(['lapis_dump' => 1, 'tables' => []]));
    symlink('/etc/passwd', "{$work}/uploads/out");
    exec(sprintf('tar -czf %s -C %s database.json uploads/out', escapeshellarg("{$dir}/symlink-attack.tar.gz"), escapeshellarg($work)));

    $this->console->call('backup:restore symlink-attack --force')->assertError();
});

it('revokes password reset tokens when an account is disabled or changes password', function () {
    $auth = $this->container->get(Auth::class);
    $resets = $this->container->get(PasswordReset::class);

    $adminId = $auth->createUser('admin@example.com', 'admin-secret-1234', 'Admin', Role::Admin);
    $editorId = $auth->createUser('editor@example.com', 'editor-secret-1234', 'Editor', Role::Editor);
    expect($adminId)->toBeGreaterThan(0);

    [$token] = $resets->create('editor@example.com', '127.0.0.1');
    expect($resets->find($token))->not->toBeNull();

    // Disabling the account invalidates the existing reset token.
    $auth->updateUser($editorId, disabled: true);
    expect($resets->find($token))->toBeNull();
    expect($resets->reset($token, 'new-password-1234'))->toBeFalse();

    // Re-enabling and changing the password clears all existing reset tokens.
    $auth->updateUser($editorId, disabled: false);
    expect($resets->find($token))->not->toBeNull();
    $auth->setPassword('editor@example.com', 'changed-secret-1234');
    expect($resets->find($token))->toBeNull();
});

it('keeps noopener and noreferrer on new-tab link blocks even with template rel', function () {
    $this->page('', 'Home');
    $this->globals(['cta' => ['href' => 'https://example.com', 'label' => 'Go', 'newTab' => true]]);

    $open = $this->container->get(Cms::class)->blockView('cta', 'link', true, ['rel' => 'nofollow', 'target' => '_self'])->open();

    expect($open)
        ->toContain('target="_blank"')
        ->toContain('nofollow')
        ->toContain('noopener')
        ->toContain('noreferrer');
});

it('does not publicly cache sitemap.xml when BASE_URI is missing', function () {
    $response = $this->visit('/sitemap.xml')->assertOk();

    $this->assertHeaderContains($response, 'Cache-Control', 'no-store');
});

it('refuses protocol-relative and CRLF redirect targets', function (string $target) {
    $redirects = $this->container->get(Redirects::class);

    expect(fn () => $redirects->add('/old', $target))->toThrow(InvalidArgumentException::class);
})->with([
    'protocol relative' => ['//evil.example/path'],
    'backslash' => ['/\\evil.example/path'],
    'crlf' => ["https://example.com\r\nSet-Cookie: a=1"],
]);

it('rejects array payloads in scalar editor API parameters cleanly with 422 instead of 500', function () {
    $this->actingAsEditor();

    $this
        ->api()
        ->post('block', ['scope' => ['x'], 'name' => ['y'], 'type' => ['z'], 'value' => 'ok'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this
        ->api()
        ->post('pages', ['title' => ['x'], 'path' => ['y'], 'type' => ['z']])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
});
