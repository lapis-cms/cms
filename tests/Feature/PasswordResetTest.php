<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Auth\PasswordReset;
use Lapis\Database\Db;
use Lapis\Tests\Helpers;
use Tempest\Http\Status;

beforeEach(function () {
    $this->container->get(Auth::class)->createUser('editor@example.com', 'old-secret-1', 'Editor');
});

it('is hidden and disabled while e-mail is not configured', function () {
    $this->assertDontSeeText($this->visit('/_lapis/login'), 'Forgot your password?');

    $this->assertSeeText($this->http->get('/_lapis/password/forgot')->assertNotFound(), 'This page does not exist');
    $this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com'])->assertNotFound();
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->http->get('/_lapis/password/reset', ['token' => 'x'])->assertNotFound();
});

it('shows the link on the login page once e-mail is configured', function () {
    $this->fakeMail();

    $this->assertSeeText($this->visit('/_lapis/login'), 'Forgot your password?');
    $this->visit('/_lapis/password/forgot')->assertOk();
});

it('sends a one-time link and sets a new password', function () {
    $mailer = $this->fakeMail('https://example.hu');

    $response = $this->http->post('/_lapis/password/forgot', ['email' => 'EDITOR@example.com'])->assertOk();
    $this->assertSeeText($response, 'If the account exists');

    expect($mailer->sent)->toHaveCount(1);
    $mail = $mailer->sent[0];
    expect($mail->to)->toBe('editor@example.com')->and($mail->text)->toContain('https://example.hu/_lapis/password/reset?token=');

    $token = Helpers::resetToken($mailer);
    $this->visit('/_lapis/password/reset', ['token' => $token])->assertOk();

    $this->http
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        ->post('/_lapis/password/reset', ['token' => $token, 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertRedirect('/_lapis/login?reset=1');

    $auth = $this->container->get(Auth::class);
    expect($auth->attempt('editor@example.com', 'new-secret-123'))->toBeTrue();

    // Used up.
    $this->visit('/_lapis/password/reset', ['token' => $token])->assertStatus(Status::GONE);
});

it('builds the link from BASE_URI, never from the Host header', function () {
    $mailer = $this->fakeMail('https://example.hu');

    $this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com'], headers: ['Host' => 'evil.example']);

    expect($mailer->sent[0]->text)->toContain('https://example.hu/')->not->toContain('evil.example');
});

it('answers the same for unknown addresses and sends nothing', function () {
    $mailer = $this->fakeMail();

    $this->assertSeeText($this->http->post('/_lapis/password/forgot', ['email' => 'nincs@example.com'])->assertOk(), 'If the account exists');
    expect($mailer->sent)->toBeEmpty();
});

it('validates the new password', function (#[SensitiveParameter] string $password, string $confirmation, string $message) {
    $mailer = $this->fakeMail();
    $this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com']);

    $response = $this->http
        ->post('/_lapis/password/reset', ['token' => Helpers::resetToken($mailer), 'password' => $password, 'password_confirmation' => $confirmation])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this->assertSeeText($response, $message);
})->with([
    ['short',         'short',         'at least 8 characters'],
    ['long-secret-1', 'long-secret-2', 'do not match'],
]);

it('rejects unknown and expired tokens', function () {
    $mailer = $this->fakeMail();
    $this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com']);
    $token = Helpers::resetToken($mailer);

    $this->http
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        ->post('/_lapis/password/reset', ['token' => 'no-such-token', 'password' => 'new-secret-123', 'password_confirmation' => 'new-secret-123'])
        ->assertStatus(Status::GONE);

    $this->container->get(Db::class)->run('UPDATE password_resets SET created_at = created_at - ?', [PasswordReset::LIFETIME + 1]);
    $this->visit('/_lapis/password/reset', ['token' => $token])->assertStatus(Status::GONE);
});

it('limits requests per account', function () {
    $mailer = $this->fakeMail();

    foreach (range(1, PasswordReset::MAX_PER_ACCOUNT + 2) as $_) {
        $this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com'])->assertOk();
    }

    expect($mailer->sent)->toHaveCount(PasswordReset::MAX_PER_ACCOUNT);
});

it('signs out other sessions after a password change', function () {
    $this->actingAsEditor('editor@example.com');
    expect($this->container->get(Auth::class)->check())->toBeTrue();

    // A second later the password is reset elsewhere.
    $this->container->get(Db::class)->run("UPDATE users SET password_changed_at = ? WHERE email = 'editor@example.com'", [time() + 1]);

    $auth = new Auth(
        $this->container->get(Db::class),
        $this->container,
        $this->container->get(Tempest\Cryptography\Password\PasswordHasher::class),
        $this->container->get(Tempest\Cryptography\Timelock::class),
    );
    expect($auth->check())->toBeFalse();
});

it('still answers when the mail server fails', function () {
    $mailer = $this->fakeMail();
    $mailer->shouldFail();

    $this->assertSeeText($this->http->post('/_lapis/password/forgot', ['email' => 'editor@example.com'])->assertOk(), 'If the account exists');
});

it('clears the cached signed-in user when deleteUser removes them', function () {
    $auth = $this->container->get(Auth::class);
    $auth->createUser('other-admin@example.com', 'other-secret-1', 'Other');
    $this->actingAsEditor('editor@example.com');
    $id = $auth->id();

    expect($id)->not->toBeNull();
    $auth->deleteUser($id);
    expect($auth->user())->toBeNull()->and($auth->check())->toBeFalse();
});
