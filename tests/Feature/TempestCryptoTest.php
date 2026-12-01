<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Content\Preview;
use Lapis\Database\Db;
use Tempest\Clock\Clock;
use Tempest\Clock\MockClock;
use Tempest\DateTime\Duration;

/*
 * Lapis keeps time with Tempest's clock, signs with its Signer, hashes
 * passwords with its PasswordHasher and times the sign-in check with its
 * Timelock: a test that swaps the clock controls all of it.
 */

it('lets a preview link expire by Tempest\'s clock', function () {
    $clock = new MockClock('2026-11-27 10:00:00');
    $this->container->singleton(Clock::class, $clock);
    $preview = $this->container->get(Preview::class);
    parse_str((string) parse_url($preview->link('promo', hours: 1), PHP_URL_QUERY), $query);

    expect($preview->activate($query['preview'], 'promo'))->toBeTrue();

    $clock->plus(Duration::hours(2));

    expect($preview->activate($query['preview'], 'promo'))->toBeFalse();
});

it('takes as long to check a wrong password as a right one', function () {
    $clock = new MockClock('2026-11-27 10:00:00');
    $this->container->singleton(Clock::class, $clock);
    $auth = $this->container->get(Auth::class);
    $auth->createUser('timing@example.com', 'right-password-123', 'Timing');

    foreach (['wrong-password-123', 'right-password-123'] as $password) {
        $start = $clock->now();
        $auth->attempt('timing@example.com', $password, '203.0.113.9');

        expect($clock->now()->since($start)->getTotalMilliseconds())->toBeGreaterThanOrEqual(300);
    }
});

it('upgrades an old bcrypt password hash on sign-in', function () {
    $auth = $this->container->get(Auth::class);
    $auth->createUser('old@example.com', 'placeholder-123', 'Old');
    $db = $this->container->get(Db::class);
    $db->run('UPDATE users SET password = ? WHERE email = ?', [password_hash('old-password-123', PASSWORD_BCRYPT), 'old@example.com']);

    expect($auth->attempt('old@example.com', 'old-password-123', '203.0.113.10'))
        ->toBeTrue()
        ->and((string) $db->value('SELECT password FROM users WHERE email = ?', ['old@example.com']))
        ->not->toStartWith('$2y$');
});
