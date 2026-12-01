<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Auth\User;
use Tempest\Auth\Authentication\Authenticator;
use Tempest\Http\Session\Session;

use function Tempest\Mapper\map;

/*
 * Who is signed in is Tempest's: its SessionAuthenticator keeps a Lapis\Auth\User
 * (a Tempest model of the users table). Lapis adds what an editor's sign-in
 * needs on top: the limits, disabled accounts, a password change signing out
 * older sessions, the editor token and edit mode.
 */

it('maps the users table to a Tempest model', function () {
    $id = $this->container->get(Auth::class)->createUser('model@example.com', 'model-password-123', 'Model', Role::Editor);

    $user = User::get($id);

    expect($user->email)
        ->toBe('model@example.com')
        ->and($user->role())
        ->toBe(Role::Editor)
        ->and($user->disabled_at)
        ->toBeNull();
});

it('keeps the password hash out of the model as an array', function () {
    $id = $this->container->get(Auth::class)->createUser('hidden@example.com', 'hidden-password-123', 'Hidden');

    expect(map(User::get($id))->toArray())->not->toHaveKey('password');
});

it('signs in through Tempest\'s authenticator', function () {
    $auth = $this->container->get(Auth::class);
    $auth->createUser('tempest@example.com', 'tempest-password-123', 'Tempest');

    expect($auth->attempt('tempest@example.com', 'tempest-password-123', '203.0.113.20'))->toBeTrue();

    $current = $this->container->get(Authenticator::class)->current();
    expect($current)
        ->toBeInstanceOf(User::class)
        ->and($current->email)
        ->toBe('tempest@example.com')
        ->and($auth->user()['email'])
        ->toBe('tempest@example.com');
});

it('clears the whole session on sign-out', function () {
    $auth = $this->container->get(Auth::class);
    $auth->createUser('out@example.com', 'out-password-123', 'Out');
    $auth->attempt('out@example.com', 'out-password-123', '203.0.113.21');
    $session = $this->container->get(Session::class);
    $session->set('something.else', 'kept before');

    $auth->logout();

    expect($auth->check())
        ->toBeFalse()
        ->and($this->container->get(Authenticator::class)->current())
        ->toBeNull()
        ->and($this->container->get(Session::class)->get('something.else'))
        ->toBeNull();
});

it('reads an unknown role as an editor, the least rights', function () {
    $auth = $this->container->get(Auth::class);
    $id = $auth->createUser('odd@example.com', 'odd-password-123', 'Odd');
    $this->container->get(Lapis\Database\Db::class)->run("UPDATE users SET role = 'owner' WHERE id = ?", [$id]);

    $auth->loginAs($id);

    expect($auth->role())->toBe(Role::Editor)->and($auth->can('settings'))->toBeFalse();
});
