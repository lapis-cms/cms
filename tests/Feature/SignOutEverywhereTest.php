<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Database\Db;
use Tempest\Http\Status;

use function Tempest\Clock\now;

it('signs out other devices and keeps this session signed in with a new token', function () {
    $clock = $this->clock('2026-01-01 10:00:00');
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $auth = $this->container->get(Auth::class);
    $old = $auth->token();
    $id = $auth->id();

    $clock->plus(60);
    $token = $this->api()->post('session/sign-out-everywhere')->assertOk()->body['token'];

    expect($token)->not->toBe($old)->and($auth->check())->toBeTrue();
    expect($this->container->get(Db::class)->value('SELECT password_changed_at FROM users WHERE id = ?', [$id]))->toBe(now()->getTimestamp()->getSeconds());
});

it('lets an admin sign another user out, but not an editor', function () {
    $auth = $this->container->get(Auth::class);
    $victim = $auth->createUser('victim@example.com', 'long-secret-2', role: Role::Editor);

    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->api()->post('users/sign-out', ['id' => $victim])->assertStatus(Status::FORBIDDEN);
    expect($this->container->get(Db::class)->value('SELECT password_changed_at FROM users WHERE id = ?', [$victim]))->toBeNull();

    $this->actingAsEditor('boss@example.com');
    $this->api()->post('users/sign-out', ['id' => $victim])->assertOk();
    expect($this->container->get(Db::class)->value('SELECT password_changed_at FROM users WHERE id = ?', [$victim]))->not->toBeNull();
    $this->api()->post('users/sign-out', ['id' => 99_999])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('ends every older session of the signed-in user and logs it', function () {
    $clock = $this->clock('2026-01-01 10:00:00');
    $auth = $this->container->get(Auth::class);
    $id = $auth->createUser('victim@example.com', 'long-secret-2', role: Role::Editor);
    $auth->loginAs($id);
    expect($auth->check())->toBeTrue();

    $clock->plus(60);
    $auth->signOutEverywhere($id);
    expect($auth->check())->toBeFalse();

    $this->actingAsEditor('boss@example.com');
    $actions = array_column($this->container->get(AuditLog::class)->list(null, '', 10, 0)['items'], 'action');
    expect($actions)->toContain('user.sessions_revoked');
});

it('signs an account out from the console', function () {
    $auth = $this->container->get(Auth::class);
    $id = $auth->createUser('victim@example.com', 'long-secret-2', role: Role::Editor);

    $this->console->call('user:sign-out victim@example.com')->assertSuccess();
    expect($this->container->get(Db::class)->value('SELECT password_changed_at FROM users WHERE id = ?', [$id]))->not->toBeNull();
    $this->console->call('user:sign-out nobody@example.com')->assertInvalid();
});
