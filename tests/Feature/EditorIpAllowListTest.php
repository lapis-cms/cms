<?php

declare(strict_types=1);

use Lapis\LapisConfig;
use Tempest\Http\Status;

it('allows every IP when unconfigured', function () {
    $this->http->fromIp('203.0.113.9')->get('/_lapis/login')->assertOk();
});

it('lets matching clients in and turns others away', function (string $allowed, string $ok, string $blocked) {
    $this->container->get(LapisConfig::class)->editorAllowedIps = [$allowed];

    $this->http->fromIp($ok)->get('/_lapis/login')->assertOk();
    $this->http->fromIp($blocked)->get('/_lapis/login')->assertStatus(Status::FORBIDDEN);
    $this->http->fromIp($blocked)->get('/_lapis/forgot-password')->assertStatus(Status::FORBIDDEN);
    $this->http->fromIp($blocked)->get('/_lapis/api/pages')->assertStatus(Status::FORBIDDEN);
    $this->http->fromIp($blocked)->post('/_lapis/login', [])->assertStatus(Status::FORBIDDEN);
})->with([
    'ipv4' => ['10.0.0.5', '10.0.0.5', '10.0.0.6'],
    'ipv4 cidr' => ['10.0.0.0/8', '10.9.8.7', '11.0.0.1'],
    'ipv6' => ['2001:db8::1', '2001:db8::1', '2001:db8::2'],
    'ipv6 cidr' => ['2001:db8::/32', '2001:db8:1::5', '2001:db9::1'],
]);

it('keeps public pages open and shows no editor outside the list', function () {
    $this->actingAsEditor();
    $this->container->get(LapisConfig::class)->editorAllowedIps = ['10.0.0.0/8'];

    $this->http->fromIp('203.0.113.9')->get('/')->assertOk();
    $this->assertDontSeeEditor($this->http->fromIp('203.0.113.9')->get('/'));
    $this->assertSeeEditor($this->http->fromIp('10.1.1.1')->get('/'));
});

it('rejects invalid entries', function (string $entry) {
    new LapisConfig(editorAllowedIps: [$entry]);
})->with(['nope', '10.0.0.0/33', '2001:db8::/129', '10.0.0.0/x', ''])->throws(Lapis\SiteCodeWasInvalid::class);
