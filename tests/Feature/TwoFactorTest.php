<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Auth\Totp;
use Lapis\Auth\TwoFactor;
use Lapis\Database\Db;
use Tempest\Clock\Clock;
use Tempest\Clock\MockClock;
use Tempest\DateTime\Duration;
use Tempest\Http\Session\Session;
use Tempest\Http\Status;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;

/*
 * Two-factor sign-in: an authenticator app's TOTP code (RFC 6238) and recovery codes.
 * A password alone never makes a session for an account that has it on.
 */

beforeEach(function () {
    $this->clock = new MockClock('2026-12-14 10:00:00');
    $this->container->singleton(Clock::class, $this->clock);
    $this->auth = $this->container->get(Auth::class);
    $this->twoFactor = $this->container->get(TwoFactor::class);
    $this->userId = $this->auth->createUser('editor@example.com', 'good-secret-123', 'Editor');
    // The app's code right now.
    $this->code = fn (#[SensitiveParameter] string $secret): string => Totp::code($secret, $this->clock->now()->getTimestamp()->getSeconds());
    // Turns two-factor on for the user: the secret and the recovery codes. Leaves the clock one step later, so the next code is a new one.
    $this->enable = function (): array {
        $setup = $this->twoFactor->setup($this->userId);
        $codes = $this->twoFactor->confirm($this->userId, ($this->code)($setup['secret']));
        $this->clock->plus(Duration::seconds(30));

        return [$setup['secret'], $codes];
    };
    // Signs out and goes through the password step again.
    $this->passwordStep = function () {
        $this->auth->logout();

        return $this->tryLogin();
    };
});

it('does not ask for a code until the setup is confirmed', function () {
    $setup = $this->twoFactor->setup($this->userId);

    expect($this->twoFactor->enabled($this->userId))->toBeFalse();
    $this->tryLogin()->assertRedirect('/contact');
    expect($this->auth->check())->toBeTrue();

    // A wrong code does not confirm it; the right one does.
    $this->auth->logout();
    expect($this->twoFactor->confirm($this->userId, '000000'))->toBeNull();
    expect($this->twoFactor->confirm($this->userId, ($this->code)($setup['secret'])))->toBeArray()->toHaveCount(10);
    expect($this->twoFactor->enabled($this->userId))->toBeTrue();
});

it('gives the setup a secret, an otpauth address and a QR code made here', function () {
    $this->settings(['site_name' => 'Acme Bakery']);
    $setup = $this->twoFactor->setup($this->userId);

    expect($setup['secret'])
        ->toMatch('/^[A-Z2-7]{32}$/')
        ->and($setup['uri'])
        ->toStartWith('otpauth://totp/Acme%20Bakery:editor%40example.com?')
        ->toContain("secret={$setup['secret']}")
        ->toContain('issuer=Acme%20Bakery')
        ->and($setup['svg'])
        ->toStartWith('<svg ')
        ->not->toContain('http://example')
        ->not->toContain('<image');
});

it('names the issuer after the site, Lapis without a name', function () {
    $this->settings(['site_name' => '']);

    expect($this->twoFactor->issuer())->toBe('Lapis');

    $this->settings(['site_name' => 'Acme']);

    expect($this->twoFactor->issuer())->toBe('Acme');
});

it('keeps the secret encrypted and the recovery codes only as hashes', function () {
    [$secret, $codes] = ($this->enable)();
    $db = $this->container->get(Db::class);
    $stored = (string) $db->value('SELECT secret FROM user_factors WHERE user_id = ?', [$this->userId]);
    $hashes = array_column($db->all('SELECT code_hash FROM user_recovery_codes WHERE user_id = ?', [$this->userId]), 'code_hash');

    expect($stored)->not->toContain($secret)->and($codes)->toHaveCount(10)->and($hashes)->toHaveCount(10);

    foreach ($codes as $code) {
        expect($code)
            ->toMatch('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/')
            ->and($hashes)
            ->not->toContain($code)->and($hashes)
            ->not->toContain(str_replace('-', replace: '', subject: $code));
    }

    expect(array_unique($codes))->toHaveCount(10);
});

it('stops at the password step: no session until the code is given', function () {
    ($this->enable)();

    $this->tryLogin()->assertRedirect('/_lapis/login/2fa');

    expect($this->auth->check())->toBeFalse()->and($this->auth->challenge())->toMatchArray(['email' => 'editor@example.com', 'redirect' => '/contact']);
    $this->visit('/_lapis/login/2fa')->assertOk();
});

it('keeps a sign-in that waits for its code out of the editor and its API', function () {
    ($this->enable)();
    $this->tryLogin()->assertRedirect('/_lapis/login/2fa');

    $this->http->get('/_lapis/api/session')->assertStatus(Status::UNAUTHORIZED);
    $this->http->get('/_lapis/api/2fa')->assertStatus(Status::UNAUTHORIZED);
    $this->http->get('/_lapis/api/pending')->assertStatus(Status::UNAUTHORIZED);
    $this->http->post('/_lapis/api/publish', [], headers: ['Content-Type' => 'application/json'])->assertStatus(Status::UNAUTHORIZED);
    $this->assertDontSeeEditor($this->visit('/contact'));
});

it('signs in with the password and the code, and only then', function () {
    [$secret] = ($this->enable)();
    $this->tryLogin()->assertRedirect('/_lapis/login/2fa');

    $this->http->post('/_lapis/login/2fa', ['code' => '000000'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->auth->check())->toBeFalse();
    expect($this->container->get(Db::class)->value('SELECT last_login_at FROM users WHERE id = ?', [$this->userId]))->toBeNull();

    $code = ($this->code)($secret);
    $this->http->post('/_lapis/login/2fa', ['code' => substr($code, offset: 0, length: 3) . ' ' . substr($code, offset: 3)])->assertRedirect('/contact');

    expect($this->auth->check())->toBeTrue();
    expect($this->container->get(Db::class)->value('SELECT last_login_at FROM users WHERE id = ?', [$this->userId]))->not->toBeNull();
    $this->assertSeeEditor($this->visit('/contact'));
});

it('changes the session id when the code completes the sign-in', function () {
    [$secret] = ($this->enable)();
    $this->tryLogin();
    $before = (string) $this->container->get(Session::class)->id;

    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');

    expect((string) $this->container->get(Session::class)->id)->not->toBe($before);
});

it('refuses a code that was used already, even inside its time window', function () {
    [$secret] = ($this->enable)();
    $code = ($this->code)($secret);

    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => $code])->assertRedirect('/contact');

    ($this->passwordStep)()->assertRedirect('/_lapis/login/2fa');
    $this->http->post('/_lapis/login/2fa', ['code' => $code])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->auth->check())->toBeFalse();

    // The next step's code is a new one.
    $this->clock->plus(Duration::seconds(30));
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');
});

it('allows one step of clock drift either way, not two', function () {
    [$secret] = ($this->enable)();
    $now = $this->clock->now()->getTimestamp()->getSeconds();

    // The setup used the step before the current one (the enable closure moved on 30 seconds).
    expect($this->twoFactor->verify($this->userId, Totp::code($secret, $now - 60)))->toBeFalse();
    expect($this->twoFactor->verify($this->userId, Totp::code($secret, $now + 60)))->toBeFalse();
    expect($this->twoFactor->verify($this->userId, Totp::code($secret, $now - 30)))->toBeFalse();
    // The next step is within the drift; and once it is used, the current one is older than the last.
    expect($this->twoFactor->verify($this->userId, Totp::code($secret, $now + 30)))->toBeTrue();
    expect($this->twoFactor->verify($this->userId, Totp::code($secret, $now)))->toBeFalse();
});

it('signs in with a recovery code once, whatever its case and dashes', function () {
    [, $codes] = ($this->enable)();
    $code = $codes[0];

    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => strtolower(str_replace('-', replace: ' ', subject: $code)), 'recovery' => '1'])->assertRedirect('/contact');
    expect($this->auth->check())->toBeTrue();
    expect($this->twoFactor->remainingRecoveryCodes($this->userId))->toBe(9);

    ($this->passwordStep)()->assertRedirect('/_lapis/login/2fa');
    $this->http->post('/_lapis/login/2fa', ['code' => $code, 'recovery' => '1'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->auth->check())->toBeFalse();
    $this->http->post('/_lapis/login/2fa', ['code' => $codes[1], 'recovery' => '1'])->assertRedirect('/contact');
});

it('does not take a recovery code in the authenticator field, or the app\'s code as a recovery code', function () {
    [$secret, $codes] = ($this->enable)();
    $this->tryLogin();

    $this->http->post('/_lapis/login/2fa', ['code' => $codes[0]])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret), 'recovery' => '1'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->auth->check())->toBeFalse();
});

it('lets a waiting sign-in expire after five minutes', function () {
    [$secret] = ($this->enable)();
    $this->tryLogin();
    $this->clock->plus(Duration::seconds(Auth::CHALLENGE_SECONDS + 1));

    $this->visit('/_lapis/login/2fa')->assertRedirect('/_lapis/login?expired=1');
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/_lapis/login?expired=1');
    expect($this->auth->check())->toBeFalse();
    $this->assertSeeText($this->visit('/_lapis/login', ['expired' => '1']), 'Your sign-in timed out');
});

it('sends someone without a password step to the sign-in form', function () {
    $this->visit('/_lapis/login/2fa')->assertRedirect('/_lapis/login?expired=1');
    $this->http->post('/_lapis/login/2fa', ['code' => '123456'])->assertRedirect('/_lapis/login?expired=1');
});

it('forgets a waiting sign-in when the next password is wrong', function () {
    ($this->enable)();
    $this->tryLogin()->assertRedirect('/_lapis/login/2fa');

    $this->tryLogin('wrong')->assertStatus(Status::UNPROCESSABLE_CONTENT);

    expect($this->auth->challenge())->toBeNull();
});

it('throttles wrong codes like wrong passwords, and the right code waits too', function () {
    [$secret] = ($this->enable)();
    $this->http->fromIp('203.0.113.50');
    $this->tryLogin();

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        $this->http->post('/_lapis/login/2fa', ['code' => '000000'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    }

    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertStatus(Status::TOO_MANY_REQUESTS);
    expect($this->auth->check())->toBeFalse();

    // Recovery codes are the same step: no way around it.
    $this->http->post('/_lapis/login/2fa', ['code' => 'AAAA-AAAA', 'recovery' => '1'])->assertStatus(Status::TOO_MANY_REQUESTS);

    // After the window it is open again.
    $this->clock->plus(Duration::seconds(Auth::WINDOW + 1));
    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');
});

it('throttles one account\'s codes across IP addresses', function () {
    [$secret] = ($this->enable)();

    foreach (range(1, 2 * Auth::MAX_PER_ACCOUNT) as $i) {
        $this->http->fromIp("198.51.100.{$i}");
        ($this->passwordStep)();
        $this->http->post('/_lapis/login/2fa', ['code' => '000000']);
    }

    $this->http->fromIp('198.51.100.200');
    ($this->passwordStep)();
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertStatus(Status::TOO_MANY_REQUESTS);
    expect($this->auth->check())->toBeFalse();
});

it('shows the code form with the right input attributes, and the recovery form on request', function () {
    ($this->enable)();
    $this->tryLogin();

    $page = $this->visit('/_lapis/login/2fa')->assertOk();
    expect((string) $page->body)
        ->toContain('inputmode="numeric"')
        ->toContain('autocomplete="one-time-code"')
        ->toContain('autofocus')
        ->toContain('Use a recovery code instead')
        ->toContain('editor@example.com')
        ->not->toContain('name="recovery"');

    $recovery = $this->visit('/_lapis/login/2fa', ['recovery' => '1'])->assertOk();
    expect((string) $recovery->body)
        ->toContain('name="recovery" value="1"')
        ->toContain('Back to authenticator code')
        ->toContain('placeholder="XXXX-XXXX"')
        ->not->toContain('one-time-code');
});

it('tells the wrong code in plain words, in English and Hungarian', function () {
    ($this->enable)();
    $this->tryLogin();

    $this->assertSeeText($this->http->post('/_lapis/login/2fa', ['code' => '000000']), 'That code is not right. Check the code in your authenticator app');
    $this->assertSeeText($this->http->post('/_lapis/login/2fa', ['code' => 'AAAA-AAAA', 'recovery' => '1']), 'That recovery code is not right, or it has been used already.');

    $this->container->get(IntlConfig::class)->currentLocale = Locale::HUNGARIAN;

    $this->assertSeeText($this->visit('/_lapis/login/2fa'), 'Kétlépcsős bejelentkezés');
    $this->assertSeeText($this->http->post('/_lapis/login/2fa', ['code' => '000000']), 'Ez a kód nem jó.');
});

it('lets a signed-in user set it up, confirm it, and see the recovery codes once', function () {
    $this->tryLogin();

    $status = $this->http->get('/_lapis/api/2fa')->assertOk()->body;
    expect($status)->toMatchArray(['enabled' => false, 'recovery_remaining' => 0]);

    $setup = $this->api()->post('2fa/setup')->assertOk()->body;
    expect($setup['secret'])->toBeString()->and($setup['svg'])->toStartWith('<svg')->and($setup['uri'])->toStartWith('otpauth://totp/');

    $this->api()->post('2fa/confirm', ['code' => '123456'])->assertStatus(Status::UNPROCESSABLE_CONTENT)->assertJsonContains(['ok' => false]);
    expect($this->twoFactor->enabled($this->userId))->toBeFalse();

    $done = $this
        ->api()
        ->post('2fa/confirm', ['code' => ($this->code)($setup['secret'])])
        ->assertOk()
        ->body;
    expect($done['recovery_codes'])->toHaveCount(10);
    expect($this->http->get('/_lapis/api/2fa')->assertOk()->body)->toMatchArray(['enabled' => true, 'recovery_remaining' => 10]);

    // Not shown again, and a second setup is refused.
    $this->api()->post('2fa/setup')->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('needs the editor token to change anything', function () {
    $this->tryLogin();

    $this->api()->post('2fa/setup', withToken: false)->assertStatus(Status::FORBIDDEN);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->api()->post('2fa/disable', ['password' => 'good-secret-123'], withToken: false)->assertStatus(Status::FORBIDDEN);
});

it('turns off with the password or a current code, and not with a wrong one', function () {
    [$secret] = ($this->enable)();
    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');

    $this->api()->post('2fa/disable')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->api()->post('2fa/disable', ['password' => 'wrong'])->assertStatus(Status::UNPROCESSABLE_CONTENT)->assertJsonContains(['error' => 'That password or code is not right.']);
    $this->api()->post('2fa/disable', ['code' => '000000'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->twoFactor->enabled($this->userId))->toBeTrue();

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->api()->post('2fa/disable', ['password' => 'good-secret-123'])->assertOk();

    expect($this->twoFactor->enabled($this->userId))->toBeFalse();
    expect($this->container->get(Db::class)->value('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ?', [$this->userId]))->toBe(0);
    ($this->passwordStep)()->assertRedirect('/contact');
});

it('turns off with a current authenticator code', function () {
    [$secret] = ($this->enable)();
    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');
    $this->clock->plus(Duration::seconds(30));

    $this
        ->api()
        ->post('2fa/disable', ['code' => ($this->code)($secret)])
        ->assertOk();

    expect($this->twoFactor->enabled($this->userId))->toBeFalse();
});

it('makes new recovery codes with the password, and the old ones stop working', function () {
    [$secret, $old] = ($this->enable)();
    $this->tryLogin();
    $this->http->post('/_lapis/login/2fa', ['code' => ($this->code)($secret)])->assertRedirect('/contact');

    $this->api()->post('2fa/recovery')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->api()->post('2fa/recovery', ['password' => 'wrong'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->twoFactor->useRecoveryCode($this->userId, $old[5]))->toBeTrue();

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $new = $this->api()->post('2fa/recovery', ['password' => 'good-secret-123'])->assertOk()->body['recovery_codes'];

    expect($new)->toHaveCount(10)->and(array_intersect($new, $old))->toBeEmpty();
    expect($this->twoFactor->useRecoveryCode($this->userId, $old[0]))->toBeFalse();
    expect($this->twoFactor->useRecoveryCode($this->userId, $new[0]))->toBeTrue();
    expect($this->twoFactor->remainingRecoveryCodes($this->userId))->toBe(9);
});

it('throttles wrong passwords at the sensitive actions too', function () {
    ($this->enable)();
    $this->http->fromIp('203.0.113.60');
    $this->tryLogin();
    $this->actingAsEditor();

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        $this->api()->post('2fa/disable', ['password' => 'wrong'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    }

    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->api()->post('2fa/disable', ['password' => 'good-secret-123'])->assertStatus(Status::TOO_MANY_REQUESTS);
    expect($this->twoFactor->enabled($this->userId))->toBeTrue();
});

it('lets an admin see who has it on and turn off another user\'s', function () {
    $writer = $this->auth->createUser('writer@example.com', 'writer-secret-1', role: Role::Editor);
    ($this->enable)();
    $this->actingAsEditor('boss@example.com');

    $list = $this->http->get('/_lapis/api/users')->assertOk()->body['items'];
    expect(array_column($list, 'two_factor', 'email'))->toBe(['boss@example.com' => false, 'editor@example.com' => true, 'writer@example.com' => false]);

    $this->api()->post('users/two-factor-reset', ['id' => $this->userId])->assertOk();
    expect($this->twoFactor->enabled($this->userId))->toBeFalse();

    // A reset of someone without it changes nothing, and is no error.
    $this->api()->post('users/two-factor-reset', ['id' => $writer])->assertOk();
    $this->api()->post('users/two-factor-reset', ['id' => 99_999])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this->auth->logout();
    $this->tryLogin()->assertRedirect('/contact');
});

it('does not let an admin reset their own two-factor that way', function () {
    $this->actingAsEditor('boss@example.com');
    $admin = (int) $this->auth->id();
    $this->twoFactor->confirm($admin, ($this->code)($this->twoFactor->setup($admin)['secret']));

    $this
        ->api()
        ->post('users/two-factor-reset', ['id' => $admin])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['error' => 'Turn off your own two-factor sign-in in your Account panel, with your password.']);
    expect($this->twoFactor->enabled($admin))->toBeTrue();
});

it('keeps editors from resetting anyone\'s two-factor', function () {
    ($this->enable)();
    $this->actingAsEditor('writer@example.com', Role::Editor);

    $this->api()->post('users/two-factor-reset', ['id' => $this->userId])->assertStatus(Status::FORBIDDEN);
    expect($this->twoFactor->enabled($this->userId))->toBeTrue();
});

it('turns it off from the console for a locked-out user', function () {
    ($this->enable)();

    $this->console->call('user:reset-2fa editor@example.com')->assertSuccess()->assertContains('Two-factor sign-in is off');
    expect($this->twoFactor->enabled($this->userId))->toBeFalse();
    $this->tryLogin()->assertRedirect('/contact');

    $this->console->call('user:reset-2fa nobody@example.com')->assertInvalid();
    $this->console->call('user:list')->assertSuccess();
});

it('marks the accounts that have it in the console list', function () {
    ($this->enable)();

    $this->console->call('user:list')->assertContains('(2FA)');
});

it('forgets the factors and recovery codes of a deleted user', function () {
    ($this->enable)();
    $this->auth->createUser('boss@example.com', 'boss-secret-123');
    $db = $this->container->get(Db::class);

    $this->auth->deleteUser($this->userId);

    expect($db->value('SELECT COUNT(*) FROM user_factors'))->toBe(0)->and($db->value('SELECT COUNT(*) FROM user_recovery_codes'))->toBe(0);
});

it('writes setting up, new codes, turning off and a reset to the audit log', function () {
    ($this->enable)();
    $this->twoFactor->regenerateRecoveryCodes($this->userId);
    $this->twoFactor->disable($this->userId);
    ($this->enable)();
    $this->twoFactor->disable($this->userId, 'two_factor_reset');
    $actions = array_column($this->container->get(Db::class)->all('SELECT action FROM audit_log ORDER BY id'), 'action');

    expect($actions)->toContain('user.two_factor_enabled', 'user.two_factor_recovery', 'user.two_factor_disabled', 'user.two_factor_reset');
});

it('lets the editor ask for the account panel and the strings it needs', function () {
    $state = $this->actingAsEditor()->editorState('/');

    expect($state['strings'])->toHaveKeys(['lapis.editor.account', 'lapis.editor.two_factor_set_up', 'lapis.editor.two_factor_reset', 'lapis.editor.two_factor_file_header']);
});
