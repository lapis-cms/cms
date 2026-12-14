<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\LapisConfig;
use Tempest\Http\Ip\TrustedProxiesConfig;
use Tempest\Http\Status;

// Fixed clock so a 60-second rate-limit window never rolls over mid-test.
beforeEach(function () {
    $this->clock('2026-06-01 12:00:00');
});

it('ignores a spoofed X-Forwarded-For by default', function () {
    $this->http->fromIp('203.0.113.60');

    // Each request claims another client, yet all count against the real address.
    foreach (range(1, end: 3) as $i) {
        $this->visit('/limited', headers: ['X-Forwarded-For' => "198.51.100.{$i}"])->assertOk();
    }

    $this->visit('/limited', headers: ['X-Forwarded-For' => '198.51.100.99'])->assertStatus(Status::TOO_MANY_REQUESTS);
});

it('counts visitors behind a trusted proxy apart', function (array $proxies, string $peer) {
    $this->container->config(new TrustedProxiesConfig(proxies: $proxies));
    $this->http->fromIp($peer);

    foreach (range(1, end: 3) as $_) {
        $this->visit('/limited', headers: ['X-Forwarded-For' => '198.51.100.1'])->assertOk();
    }

    $this->visit('/limited', headers: ['X-Forwarded-For' => '198.51.100.1'])->assertStatus(Status::TOO_MANY_REQUESTS);
    $this->visit('/limited', headers: ['X-Forwarded-For' => '198.51.100.2'])->assertOk();
})->with([
    'exact IP' => [['203.0.113.61'], '203.0.113.61'],
    'IPv4 CIDR' => [['203.0.113.0/24'], '203.0.113.61'],
    'IPv6 CIDR' => [['2001:db8::/32'], '2001:db8::7'],
    'any' => [['*'], '203.0.113.61'],
]);

it('ignores the header from a peer that is not a trusted proxy', function () {
    $this->container->config(new TrustedProxiesConfig(proxies: ['203.0.113.0/24']));
    $this->http->fromIp('192.0.2.5');

    foreach (range(1, end: 3) as $i) {
        $this->visit('/limited', headers: ['X-Forwarded-For' => "198.51.100.{$i}"])->assertOk();
    }

    $this->visit('/limited', headers: ['X-Forwarded-For' => '198.51.100.9'])->assertStatus(Status::TOO_MANY_REQUESTS);
});

it('resolves a multi-hop chain from the right, stopping at the first untrusted hop', function () {
    $this->container->config(new TrustedProxiesConfig(proxies: ['203.0.113.0/24', '10.0.0.0/8']));
    $this->http->fromIp('203.0.113.61');

    // The client wrote "1.1.1.1" itself; the proxy appended the address it saw (198.51.100.7) and its own hop.
    $chain = ['X-Forwarded-For' => '1.1.1.1, 198.51.100.7, 10.0.0.2'];

    foreach (range(1, end: 3) as $_) {
        $this->visit('/limited', headers: $chain)->assertOk();
    }

    // Changing the spoofed left part changes nothing: still the same client, still limited.
    $this->visit('/limited', headers: ['X-Forwarded-For' => '2.2.2.2, 198.51.100.7, 10.0.0.2'])->assertStatus(Status::TOO_MANY_REQUESTS);
    $this->visit('/limited', headers: ['X-Forwarded-For' => '1.1.1.1, 198.51.100.8, 10.0.0.2'])->assertOk();
});

it('falls back to the peer for malformed headers, never keying on the garbage', function (string $value) {
    $this->container->config(new TrustedProxiesConfig(proxies: ['203.0.113.0/24']));
    $this->http->fromIp('203.0.113.61');

    foreach (range(1, end: 3) as $_) {
        $this->visit('/limited', headers: ['X-Forwarded-For' => $value])->assertOk();
    }

    $this->visit('/limited', headers: ['X-Forwarded-For' => "{$value}x"])->assertStatus(Status::TOO_MANY_REQUESTS);
})->with(['not an ip', "1.1.1.1'; DROP TABLE x;--", '999.1.1.1', '<script>']);

it('throttles logins per real client behind a trusted proxy', function () {
    $this->container->get(Auth::class)->createUser('editor@example.com', 'good-secret-123', 'Editor');
    $this->container->config(new TrustedProxiesConfig(proxies: ['203.0.113.0/24']));
    $this->http->fromIp('203.0.113.61');

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $_) {
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        $this->tryLoginBehindProxy('198.51.100.1', password: 'wrong');
    }

    $this->tryLoginBehindProxy('198.51.100.1')->assertStatus(Status::TOO_MANY_REQUESTS);
    // Another visitor behind the same proxy is not locked out.
    $this->tryLoginBehindProxy('198.51.100.2')->assertRedirect();
});

it('keeps X-Forwarded-For out of the login throttle without a trusted proxy', function () {
    $this->container->get(Auth::class)->createUser('editor@example.com', 'good-secret-123', 'Editor');
    $this->http->fromIp('203.0.113.62');

    foreach (range(1, Auth::MAX_PER_ACCOUNT) as $i) {
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        $this->tryLoginBehindProxy("198.51.100.{$i}", password: 'wrong');
    }

    $this->tryLoginBehindProxy('198.51.100.200')->assertStatus(Status::TOO_MANY_REQUESTS);
});

it('trusts no proxy in the booted app unless configured', function () {
    expect($this->container->get(TrustedProxiesConfig::class)->proxies)->toBeEmpty();
});

it('believes X-Forwarded-Proto for the sitemap only from a trusted proxy', function () {
    $proto = ['X-Forwarded-Proto' => 'https'];
    $_SERVER['REMOTE_ADDR'] = '203.0.113.61'; // the connecting peer, as PHP's server sets it

    try {
        expect((string) $this->visit('/sitemap.xml', headers: $proto)->body)->not->toContain('https://');

        $this->container->singleton(LapisConfig::class, new LapisConfig(trustedProxies: ['203.0.113.0/24']));

        expect((string) $this->visit('/sitemap.xml', headers: $proto)->body)->toContain('https://');
    } finally {
        unset($_SERVER['REMOTE_ADDR']);
    }
});
