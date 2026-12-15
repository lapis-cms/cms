<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Lapis\Tests\Helpers;
use Tempest\Http\Session\Session;
use Tempest\Http\Status;

beforeEach(function () {
    $this->container->get(Auth::class)->createUser('editor@example.com', 'good-secret-123', 'Editor');
});

it('logs successful sign-ins with client IP and sanitized truncated user-agent summary', function () {
    $longAgent = "Mozilla/5.0\t<script>alert(1)</script> (X11; Linux x86_64) " . str_repeat('Chrome/131.0 ', times: 20);

    $this->http
        ->fromIp('203.0.113.10')
        ->post(
            '/_lapis/login',
            [
                'email' => 'editor@example.com',
                // @mago-expect lint:no-literal-password made-up test data, no real secret.
                'password' => 'good-secret-123',
                'redirect' => '/contact',
            ],
            headers: ['User-Agent' => $longAgent],
        )
        ->assertRedirect('/contact');

    // Control characters and invalid UTF-8 passed directly into Auth::attempt() are also stripped.
    $this->http->post('/_lapis/logout');
    $auth = $this->container->get(Auth::class);
    expect($auth->attempt('editor@example.com', 'good-secret-123', '203.0.113.10', "Curl/8.5\r\n\0\xff\xfe  <b>ok</b>"))->toBeTrue();

    $entries = $this->container->get(AuditLog::class)->list(action: 'auth.login')['items'];

    expect($entries)->toHaveCount(2);
    $directEntry = $entries[0];
    $httpEntry = $entries[1];

    expect($httpEntry['action'])
        ->toBe('auth.login')
        ->and($httpEntry['subject'])
        ->toBe('editor@example.com')
        ->and($httpEntry['user'])
        ->toBe('Editor')
        ->and($httpEntry['detail']['ip'])
        ->toBe('203.0.113.10')
        ->and($httpEntry['detail']['user_agent'])
        ->toStartWith('Mozilla/5.0 alert(1) (X11; Linux x86_64)')
        ->and($httpEntry['detail']['user_agent'])
        ->not->toContain('<script>')->and($httpEntry['detail']['user_agent'])
        ->not->toContain("\t")->and(mb_strlen((string) $httpEntry['detail']['user_agent']))->toBeLessThanOrEqual(160)->and($directEntry['detail']['user_agent'])
        ->not->toContain("\n")->and($directEntry['detail']['user_agent'])
        ->not->toContain("\0")->and($directEntry['detail']['user_agent'])->toContain('Curl/8.5')->and($directEntry['detail']['user_agent'])->toContain('ok');
});

it('logs failed sign-ins with email and IP and never logs passwords', function () {
    $secretAttempt = 'wrong-password-do-not-log-999';

    $this->http->fromIp('203.0.113.11');
    $this->tryLogin($secretAttempt)->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->tryLogin($secretAttempt, 'nobody@example.com')->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $entries = $this->container->get(AuditLog::class)->list(action: 'auth')['items'];

    expect($entries)
        ->toHaveCount(2)
        ->and($entries[0]['action'])
        ->toBe('auth.login_failed')
        ->and($entries[0]['subject'])
        ->toBe('nobody@example.com')
        ->and($entries[0]['user_id'])
        ->toBeNull()
        ->and($entries[0]['user'])
        ->toBeEmpty()
        ->and($entries[0]['detail'])
        ->toBe(['ip' => '203.0.113.11'])
        ->and($entries[1]['action'])
        ->toBe('auth.login_failed')
        ->and($entries[1]['subject'])
        ->toBe('editor@example.com');

    $rawRows = $this->container->get(Db::class)->all('SELECT subject, detail FROM audit_log');
    expect(json_encode($rawRows))->not->toContain($secretAttempt);
});

it('logs account and IP lockouts when login throttling triggers', function () {
    $this->http->fromIp('203.0.113.12');

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        $this->tryLogin('wrong')->assertStatus(Status::UNPROCESSABLE_CONTENT);
        $this->container->get(Session::class)->clear();
    }

    $this->tryLogin()->assertStatus(Status::TOO_MANY_REQUESTS);

    $lockouts = $this->container->get(AuditLog::class)->list(action: 'auth.lockout')['items'];
    expect($lockouts)
        ->toHaveCount(1)
        ->and($lockouts[0]['subject'])
        ->toBe('editor@example.com')
        ->and($lockouts[0]['user_id'])
        ->toBeNull()
        ->and($lockouts[0]['detail'])
        ->toBe(['ip' => '203.0.113.12', 'scope' => 'account']);

    $this->http->fromIp('203.0.113.13');

    foreach (range(1, Auth::MAX_PER_IP) as $i) {
        $this->tryLogin('wrong', "spray{$i}@example.com");
    }

    $this->tryLogin()->assertStatus(Status::TOO_MANY_REQUESTS);

    $allLockouts = $this->container->get(AuditLog::class)->list(action: 'auth.lockout')['items'];
    expect($allLockouts)
        ->toHaveCount(2)
        ->and($allLockouts[0]['detail'])
        ->toBe(['ip' => '203.0.113.13', 'scope' => 'ip']);
});

it('logs sign-outs only for signed-in users', function () {
    $this->http->fromIp('203.0.113.14');
    $this->http->post('/_lapis/logout');
    expect($this->container->get(AuditLog::class)->list(action: 'auth.logout')['items'])->toBeEmpty();

    $this->tryLogin()->assertRedirect('/contact');
    $this->http->post('/_lapis/logout');

    $logouts = $this->container->get(AuditLog::class)->list(action: 'auth.logout')['items'];
    expect($logouts)
        ->toHaveCount(1)
        ->and($logouts[0]['subject'])
        ->toBe('editor@example.com')
        ->and($logouts[0]['user'])
        ->toBe('Editor')
        ->and($logouts[0]['detail'])
        ->toBe(['ip' => '203.0.113.14']);
});

it('logs password reset requests and completions without leaking secrets', function () {
    $mailer = $this->fakeMail('https://example.test');
    $this->http->fromIp('203.0.113.15');

    $this->http->post('/_lapis/password/forgot', ['email' => 'EDITOR@example.com'])->assertOk();

    $requested = $this->container->get(AuditLog::class)->list(action: 'auth.password_reset_requested')['items'];
    expect($requested)
        ->toHaveCount(1)
        ->and($requested[0]['subject'])
        ->toBe('editor@example.com')
        ->and($requested[0]['user_id'])
        ->toBeNull()
        ->and($requested[0]['user'])
        ->toBeEmpty()
        ->and($requested[0]['detail'])
        ->toBe(['ip' => '203.0.113.15']);

    $token = Helpers::resetToken($mailer);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $newPassword = 'brand-new-secret-987';
    $this->http->fromIp('203.0.113.16');
    $this->http
        ->post('/_lapis/password/reset', [
            'token' => $token,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])
        ->assertRedirect('/_lapis/login?reset=1');

    $completed = $this->container->get(AuditLog::class)->list(action: 'auth.password_reset')['items'];
    expect($completed)
        ->toHaveCount(1)
        ->and($completed[0]['subject'])
        ->toBe('editor@example.com')
        ->and($completed[0]['user'])
        ->toBe('Editor')
        ->and($completed[0]['detail'])
        ->toBe(['ip' => '203.0.113.16']);

    $rawRows = $this->container->get(Db::class)->all('SELECT subject, detail FROM audit_log');
    expect(json_encode($rawRows))->not->toContain($newPassword)->and(json_encode($rawRows))->not->toContain($token);
});

it('sends NewSignInMail only when signing in from an unseen IP after the first login', function () {
    $mailer = $this->fakeMail('https://example.test');

    // First login: never sends an alert.
    $this->http->fromIp('203.0.113.20');
    $this->tryLogin()->assertRedirect('/contact');
    expect($mailer->sent)->toBeEmpty();

    // Same IP again: no alert.
    $this->http->post('/_lapis/logout');
    $this->tryLogin()->assertRedirect('/contact');
    expect($mailer->sent)->toBeEmpty();

    // New IP: sends alert.
    $this->http->post('/_lapis/logout');
    $this->http->fromIp('198.51.100.42');
    $this->tryLogin()->assertRedirect('/contact');

    expect($mailer->sent)->toHaveCount(1);
    $mail = $mailer->sent[0];
    expect($mail->to)
        ->toBe('editor@example.com')
        ->and($mail->subject)
        ->toContain('Test site')
        ->and($mail->text)
        ->toContain('198.51.100.42')
        ->and($mail->text)
        ->toContain('UTC')
        ->and($mail->text)
        ->toContain('change your password')
        ->and($mail->html)
        ->toContain('198.51.100.42')
        ->and($mail->html)
        ->toContain('https://example.test/_lapis/password/forgot');

    // Same new IP a second time: now known, so no repeat alert.
    $this->http->post('/_lapis/logout');
    $this->tryLogin()->assertRedirect('/contact');
    expect($mailer->sent)->toHaveCount(1);
});

it('treats equivalent IPv6 notations as the same IP for sign-in alerts', function () {
    $mailer = $this->fakeMail('https://example.test');

    $this->http->fromIp('2001:db8::1');
    $this->tryLogin()->assertRedirect('/contact');
    $this->http->post('/_lapis/logout');

    $this->http->fromIp('2001:0db8:0000:0000:0000:0000:0000:0001');
    $this->tryLogin()->assertRedirect('/contact');

    expect($mailer->sent)->toBeEmpty();
});

it('never breaks login when mail is unconfigured or fails to send', function () {
    // Mail unconfigured: first login + new-IP login both succeed cleanly.
    $this->http->fromIp('203.0.113.30');
    $this->tryLogin()->assertRedirect('/contact');
    $this->http->post('/_lapis/logout');
    $this->http->fromIp('198.51.100.31');
    $this->tryLogin()->assertRedirect('/contact');
    expect($this->container->get(Auth::class)->check())->toBeTrue();

    // Mail configured, transport fails on the new-IP alert: login still succeeds.
    $this->http->post('/_lapis/logout');
    $mailer = $this->fakeMail('https://example.test');
    $mailer->shouldFail();
    $this->http->fromIp('198.51.100.32');
    $this->tryLogin()->assertRedirect('/contact');

    expect($this->container->get(Auth::class)->check())->toBeTrue()->and($mailer->failed)->toHaveCount(1);
});

it('respects notifyNewSignInIp config and AUTH_NOTIFY_NEW_IP environment setting', function () {
    $mailer = $this->fakeMail('https://example.test');

    $this->container->get(LapisConfig::class)->notifyNewSignInIp = false;
    $this->http->fromIp('203.0.113.40');
    $this->tryLogin()->assertRedirect('/contact');
    $this->http->post('/_lapis/logout');
    $this->http->fromIp('198.51.100.41');
    $this->tryLogin()->assertRedirect('/contact');
    expect($mailer->sent)->toBeEmpty();

    $this->container->get(LapisConfig::class)->notifyNewSignInIp = true;
    putenv('AUTH_NOTIFY_NEW_IP=false');

    try {
        $this->http->post('/_lapis/logout');
        $this->http->fromIp('198.51.100.42');
        $this->tryLogin()->assertRedirect('/contact');
        expect($mailer->sent)->toBeEmpty();
    } finally {
        putenv('AUTH_NOTIFY_NEW_IP');
    }
});

it('exposes auth events under action=auth and keeps them out of action=changes', function () {
    $log = $this->container->get(AuditLog::class);
    $log->record('signed_in', 'editor@example.com');

    $this->http->fromIp('203.0.113.50');
    $this->tryLogin('wrong')->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->tryLogin()->assertRedirect('/contact');
    $log->record('settings.saved', 'Settings');

    $authActions = array_column($this->http->get('/_lapis/api/log', ['action' => 'auth'])->assertOk()->body['items'], 'action');
    $changeActions = array_column($this->http->get('/_lapis/api/log', ['action' => 'changes'])->assertOk()->body['items'], 'action');

    expect($authActions)
        ->toContain('auth.login', 'auth.login_failed', 'signed_in')
        ->not->toContain('settings.saved')->and($changeActions)->toContain('settings.saved')
        ->not->toContain('auth.login', 'auth.login_failed', 'signed_in');
});
