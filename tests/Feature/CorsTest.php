<?php

declare(strict_types=1);

use Lapis\Middleware\Cors;
use Tempest\Http\Status;

$preflight = fn (string $origin, string $method = 'POST', string $headers = 'content-type') => [
    'Origin' => $origin,
    'Access-Control-Request-Method' => $method,
    'Access-Control-Request-Headers' => $headers,
    'Sec-Fetch-Site' => 'cross-site',
];

it('answers a preflight from a listed origin', function () use ($preflight) {
    $response = $this->http
        ->options('/shared/notes', headers: $preflight('https://app.example.com', headers: 'Content-Type, X-Evil'))
        ->assertStatus(Status::NO_CONTENT)
        ->assertHeaderContains('Access-Control-Allow-Origin', 'https://app.example.com')
        ->assertHeaderContains('Access-Control-Allow-Methods', 'GET, POST')
        ->assertHeaderContains('Access-Control-Allow-Headers', 'Content-Type')
        ->assertHeaderContains('Access-Control-Allow-Credentials', 'true')
        ->assertHeaderContains('Access-Control-Max-Age', '600');

    $this->assertHeaderContains($response, 'Vary', 'Origin');
    expect($response->response->getHeader('Access-Control-Allow-Headers')->values)->toBe(['Content-Type']);
});

it('matches subdomains of a wildcard origin, but not the bare domain or look-alikes', function () use ($preflight) {
    $this->http->options('/shared/notes', headers: $preflight('https://shop.partner.test'))
        ->assertHeaderContains('Access-Control-Allow-Origin', 'https://shop.partner.test');

    foreach (['https://partner.test', 'https://evilpartner.test', 'http://shop.partner.test', 'https://shop.partner.test.evil.com'] as $origin) {
        $this->http
            ->options('/shared/notes', headers: $preflight($origin))
            ->assertStatus(Status::NO_CONTENT)
            ->assertDoesNotHaveHeader('Access-Control-Allow-Origin');
    }
});

it('gives no CORS headers to an unlisted origin or method', function () use ($preflight) {
    $this->http->options('/shared/notes', headers: $preflight('https://evil.example'))->assertDoesNotHaveHeader('Access-Control-Allow-Origin');

    $this->http->options('/shared/notes', headers: $preflight('https://app.example.com', method: 'PUT'))->assertDoesNotHaveHeader('Access-Control-Allow-Origin');
});

it('adds the headers to the real request and lets a listed origin post cross-site', function () {
    $this->http
        ->get('/shared/notes', headers: ['Origin' => 'https://app.example.com', 'Sec-Fetch-Site' => 'cross-site'])
        ->assertOk()
        ->assertHeaderContains('Access-Control-Allow-Origin', 'https://app.example.com')
        ->assertHeaderContains('Access-Control-Expose-Headers', 'X-Total')
        ->assertJson(['notes' => ['first']]);

    $this->http
        ->post('/shared/notes', ['text' => 'hi'], headers: ['Origin' => 'https://app.example.com', 'Sec-Fetch-Site' => 'cross-site'])
        ->assertOk()
        ->assertHeaderContains('Access-Control-Allow-Origin', 'https://app.example.com')
        ->assertJson(['added' => 'hi']);
});

it('still blocks cross-site writes from other origins and with unlisted methods', function () {
    $this->http
        ->post('/shared/notes', ['text' => 'hi'], headers: ['Origin' => 'https://evil.example', 'Sec-Fetch-Site' => 'cross-site'])
        ->assertStatus(Status::FORBIDDEN)
        ->assertDoesNotHaveHeader('Access-Control-Allow-Origin');

    $this->http->put('/shared/notes', headers: ['Origin' => 'https://app.example.com', 'Sec-Fetch-Site' => 'cross-site'])
        ->assertStatus(Status::FORBIDDEN);

    // The trust does not carry over to the next request.
    $this->http->post('/shared/notes', ['text' => 'hi'], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(Status::FORBIDDEN);
});

it('opens a path for everyone with *, reads only', function () {
    $response = $this->http
        ->get('/open/feed', headers: ['Origin' => 'https://anyone.example', 'Sec-Fetch-Site' => 'cross-site'])
        ->assertOk()
        ->assertHeaderContains('Access-Control-Allow-Origin', '*')
        ->assertDoesNotHaveHeader('Access-Control-Allow-Credentials');

    expect($response->response->getHeader('Vary')->values ?? [])->not->toContain('Origin');

    // `*` is no trust: a cross-site POST still needs #[CrossSite] or #[ApiKey].
    $this->http->post('/open/feed', headers: ['Origin' => 'https://anyone.example', 'Sec-Fetch-Site' => 'cross-site'])->assertStatus(Status::FORBIDDEN);
});

it('answers OPTIONS without Cors with the allowed methods', function () {
    $this->http->options('/shared/notes')->assertStatus(Status::NO_CONTENT); // Cors there, but no preflight
    $this->http->options('/contact')->assertStatus(Status::NO_CONTENT)->assertHeaderContains('Allow', 'GET, HEAD, OPTIONS');
    $this->http->options('/no-such-page')->assertNotFound();
});

it('rejects a wrong configuration', function (array $args) {
    new Cors(...$args);
})
    ->throws(Lapis\SiteCodeWasInvalid::class)
    ->with([
        'no origins' => [['origins' => []]],
        'credentials for everyone' => [['origins' => ['*'], 'credentials' => true]],
        'a path in the origin' => [['origins' => ['https://example.com/app']]],
    ]);
