<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Database\Db;
use Tempest\Http\Status;

it('keeps existing users admins and gives new ones the chosen role', function () {
    $auth = $this->container->get(Auth::class);
    $admin = $auth->createUser('admin@example.com', 'long-secret-1');
    $editor = $auth->createUser('writer@example.com', 'long-secret-2', role: Role::Editor);

    $roles = array_column($auth->users(), 'role', 'email');
    expect($roles)->toBe(['admin@example.com' => 'admin', 'writer@example.com' => 'editor']);

    $auth->loginAs($editor);
    expect($auth->can('settings'))->toBeFalse()->and($auth->can('content'))->toBeTrue();
    $auth->loginAs($admin);
    expect($auth->can('settings'))->toBeTrue()->and($auth->can('log'))->toBeTrue();
});

it('lets editors work on content but not on settings, users, redirects and the log', function () {
    $this->actingAsEditor('writer@example.com', Role::Editor);

    $this->api()->saveBlock('global', 'footer_note', 'Edited by an editor')->assertOk();
    $this->api()->post('publish')->assertOk();

    $this
        ->api()
        ->post('settings', ['values' => ['site_name' => 'Taken over']])
        ->assertStatus(Status::FORBIDDEN)
        ->assertJson(['ok' => false, 'error' => 'Only admins can do this.']);
    $this->api()->post('redirects', ['from' => '/old', 'to' => '/new'])->assertStatus(Status::FORBIDDEN);
    $this->http->get('/_lapis/api/users')->assertStatus(Status::FORBIDDEN);
    $this->http->get('/_lapis/api/log')->assertStatus(Status::FORBIDDEN);

    // The SEO checks stay; the admin's lists are left out.
    expect($this->http->get('/_lapis/api/seo')->assertOk()->body)->toMatchArray(['redirects' => null, 'notFound' => null]);

    $state = $this->editorState('/');
    expect($state['user']['role'])->toBe('editor')->and($state['can'])->toBe(['settings' => false, 'users' => false, 'redirects' => false, 'log' => false]);
});

it('lets admins manage users, but never leaves the site without an admin', function () {
    $this->actingAsEditor('boss@example.com');
    $me = $this->container->get(Auth::class)->id();

    $created = $this->api()->post('users', ['email' => 'New.Writer@example.com', 'name' => 'Writer', 'role' => 'editor'])->assertOk()->body;
    expect($created['password'])->toBeString()->toHaveLength(16)->and($created['invited'])->toBeFalse();
    expect($this->container->get(Auth::class)->attempt('new.writer@example.com', $created['password']))->toBeTrue();
    $this->container->get(Auth::class)->loginAs($me);

    $this
        ->api()
        ->post('users', ['email' => 'new.writer@example.com', 'role' => 'editor'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['errors' => ['email' => 'This user already exists.']]);
    $this->api()->post('users', ['email' => 'x@example.com', 'role' => 'owner'])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    // Promote, demote, disable.
    $this->api()->post('users/update', ['id' => $created['id'], 'role' => 'admin'])->assertOk();
    $this->api()->post('users/update', ['id' => $created['id'], 'role' => 'editor', 'disabled' => true])->assertOk();
    $users = array_column($this->http->get('/_lapis/api/users')->assertOk()->body['items'], null, 'email');
    expect($users['new.writer@example.com'])->toMatchArray(['role' => 'editor', 'disabled' => true]);

    // Not yourself, and not the last admin.
    $this->api()->post('users/update', ['id' => $me, 'role' => 'editor'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->post('users/delete', ['id' => $me])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect(fn () => $this->container->get(Auth::class)->updateUser($me, role: Role::Editor))->toThrow(InvalidArgumentException::class, 'at least one active admin');

    $this->api()->post('users/delete', ['id' => $created['id']])->assertOk();
    expect($this->container->get(Db::class)->value('SELECT COUNT(*) FROM users WHERE email = ?', ['new.writer@example.com']))->toBe(0);
});

it('signs a disabled account out and refuses its password', function () {
    $auth = $this->container->get(Auth::class);
    $auth->createUser('admin@example.com', 'long-secret-1');
    $id = $auth->createUser('gone@example.com', 'long-secret-2', role: Role::Editor);

    $auth->loginAs($id);
    expect($auth->check())->toBeTrue();

    $auth->updateUser($id, disabled: true);
    expect($auth->check())->toBeFalse()->and($auth->attempt('gone@example.com', 'long-secret-2'))->toBeFalse();

    $auth->updateUser($id, disabled: false);
    expect($auth->attempt('gone@example.com', 'long-secret-2'))->toBeTrue();
});

it('protects pages and page functions by role with RequireRole', function () {
    $this->visit('/admin-only')->assertRedirect('/_lapis/login?redirect=%2Fadmin-only');

    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->visit('/admin-only')->assertStatus(Status::FORBIDDEN);

    $this->actingAsEditor('boss@example.com');
    $this->assertSeeText($this->visit('/admin-only')->assertOk(), 'Admins only');
    expect((string) $this->visit('/sitemap.xml')->body)->not->toContain('admin-only');
});

it('logs who published or changed what', function () {
    $this->actingAsEditor('boss@example.com');
    $page = $this->page('about', 'About')->page;

    $this->api()->saveBlock($page->scope(), 'body', 'Hello')->assertOk();
    $this
        ->api()
        ->post('publish', ['scopes' => [$page->scope()]])
        ->assertOk();
    $this
        ->api()
        ->post('page', ['id' => $page->id, 'changes' => ['title' => 'About us']])
        ->assertOk();
    $this
        ->api()
        ->post('settings', ['values' => ['site_name' => 'New name']])
        ->assertOk();
    $this->api()->post('users', ['email' => 'writer@example.com', 'role' => 'editor'])->assertOk();
    $this->table('products')->create(['name' => 'Single']);

    $log = $this->http->get('/_lapis/api/log')->assertOk()->body;
    $actions = array_column($log['items'], 'action');

    expect($actions)->toContain('published', 'page.updated', 'settings.saved', 'user.created', 'data.created')->and($log['items'][0]['user'])->toBe('Test Editor');

    $published = array_values(array_filter($log['items'], static fn ($i) => 'published' === $i['action']))[0];
    expect($published)
        ->toMatchArray(['subject' => 'About', 'url' => '/about'])
        ->and(array_values(array_filter($log['items'], static fn ($i) => 'page.updated' === $i['action']))[0]['detail'])
        ->toBe(['title' => ['from' => 'About', 'to' => 'About us']]);

    // Filters: by action prefix and by user.
    expect(array_unique(array_column($this->http->get('/_lapis/api/log', ['action' => 'page'])->body['items'], 'action')))->toBe(['page.updated', 'page.created']);
    expect($this->http->get('/_lapis/api/log', ['user' => 999])->body['total'])->toBe(0);
});

it('filters the sign-ins out of the log with action=changes', function () {
    $log = $this->container->get(AuditLog::class);
    $log->record('signed_in', 'boss@example.com');
    $log->record('settings.saved', 'Settings');
    $this->actingAsEditor('boss@example.com');

    $actions = array_column($this->http->get('/_lapis/api/log', ['action' => 'changes'])->body['items'], 'action');

    expect($actions)->toContain('settings.saved')->not->toContain('signed_in');
});

it('prunes the log after auditLogDays', function () {
    $db = $this->container->get(Db::class);
    $db->insert('audit_log', ['action' => 'published', 'created_at' => gmdate('Y-m-d H:i:s', time() - (400 * 86_400))]);
    $db->insert('audit_log', ['action' => 'published', 'created_at' => gmdate('Y-m-d H:i:s')]);

    expect($this->container->get(AuditLog::class)->prune())->toBe(1);
    $this->console->call('log:prune')->assertSuccess();
    expect($db->value('SELECT COUNT(*) FROM audit_log'))->toBe(1);
});

it('manages roles from the console', function () {
    $this->console->call('user:create --email=chief@example.com --name=Chief --password=long-secret')->assertSuccess();
    $this->console->call('user:create --email=writer@example.com --name=W --password=long-secret --role=editor')->assertSuccess()->assertContains('(editor)');
    $this->console->call('user:create --email=x@example.com --name=X --password=long-secret --role=owner')->assertInvalid();
    $this->console->call('user:list')->assertSuccess()->assertContains('writer@example.com')->assertContains('editor');
    $this->console->call('user:role writer@example.com admin')->assertSuccess();
    $this->console->call('user:disable writer@example.com')->assertSuccess();
    $this->console->call('user:list')->assertContains('(disabled)');
    $this->console->call('user:enable writer@example.com')->assertSuccess();
    $this->console->call('user:role chief@example.com editor')->assertSuccess();
    $this->console->call('user:role writer@example.com editor')->assertInvalid()->assertContains('at least one active admin');
});
