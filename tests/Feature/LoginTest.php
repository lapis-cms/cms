<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Tempest\Http\Session\Session;
use Tempest\Http\Status;

beforeEach(function () {
    $this->container->get(Auth::class)->createUser('editor@example.com', 'good-secret-123', 'Editor');
});

it('signs in with the right password', function () {
    $this->tryLogin()->assertRedirect('/contact');

    expect($this->container->get(Auth::class)->check())->toBeTrue();
});

it('rejects a wrong password', function () {
    $this->tryLogin('wrong')->assertStatus(Status::UNPROCESSABLE_CONTENT);

    expect($this->container->get(Auth::class)->check())->toBeFalse();
});

it('changes the session id on login (session fixation)', function () {
    $session = $this->container->get(Session::class);
    $before = (string) $session->id;

    $this->tryLogin();

    expect((string) $session->id)->not->toBe($before);
});

it('changes the session id on logout', function () {
    $this->tryLogin();
    $session = $this->container->get(Session::class);
    $before = (string) $session->id;

    $this->http->post('/_lapis/logout');

    expect((string) $session->id)
        ->not
        ->toBe($before)
        ->and($this->container->get(Auth::class)->check())
        ->toBeFalse();
});

it('throttles by IP, even with a fresh session', function () {
    $this->http->fromIp('203.0.113.7');

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        $this->tryLogin('wrong')->assertStatus(Status::UNPROCESSABLE_CONTENT);
        $this->container->get(Session::class)->clear();
    }

    // Even the right password is refused while throttled.
    $this->tryLogin()->assertStatus(Status::TOO_MANY_REQUESTS);
    expect($this->container->get(Auth::class)->check())->toBeFalse();
});

it('throttles password spraying across accounts from one IP', function () {
    $this->http->fromIp('203.0.113.8');

    foreach (range(1, Auth::MAX_PER_IP) as $i) {
        $this->tryLogin('wrong', "user{$i}@example.com");
    }

    $this->tryLogin()->assertStatus(Status::TOO_MANY_REQUESTS);
});

it('does not throttle other IPs', function () {
    $this->http->fromIp('203.0.113.9');

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        $this->tryLogin('wrong');
    }

    $this->http->fromIp('198.51.100.1');
    $this->tryLogin()->assertRedirect('/contact');
});

it('does not redirect off-site after login', function () {
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->http->post('/_lapis/login', ['email' => 'editor@example.com', 'password' => 'good-secret-123', 'redirect' => '//evil.example'])->assertRedirect('/');
});
