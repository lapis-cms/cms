<?php

declare(strict_types=1);

use Lapis\Assets\TempestHttpFetcher;
use Tempest\HttpClient\Testing\MockClient;

/*
 * The fetcher behind HttpFetcher: Tempest's HTTP client over a PSR-18 client
 * (Guzzle on a site, Tempest's MockClient here). Downloads follow redirects
 * and throw on errors, a POST never throws.
 */

$fetcher = static fn (MockClient $client): TempestHttpFetcher => new TempestHttpFetcher(calls: $client, downloads: $client);

it('downloads a body', function () use ($fetcher) {
    $client = MockClient::fake(['https://cdn.example/a.js' => MockClient::response('export default 1;')]);

    expect($fetcher($client)->get('https://cdn.example/a.js'))->toBe('export default 1;');
    $client->assertHeaderEquals('User-Agent', 'lapis-cms');
});

it('follows a redirect, as a download needs', function () use ($fetcher) {
    $client = MockClient::fake([
        'https://cdn.example/pkg/+esm' => MockClient::response(null, 302, ['Location' => '/pkg@2.0.0/+esm']),
        'https://cdn.example/pkg@2.0.0/+esm' => MockClient::response('export default 2;'),
    ]);

    expect($fetcher($client)->get('https://cdn.example/pkg/+esm'))->toBe('export default 2;');
});

it('does not follow a redirect from https to http', function () use ($fetcher) {
    $client = MockClient::fake(['https://cdn.example/a.js' => MockClient::response(null, 301, ['Location' => 'http://cdn.example/a.js'])]);

    $fetcher($client)->get('https://cdn.example/a.js');
})->throws(RuntimeException::class, 'too many redirects');

it('stops after five redirects', function () use ($fetcher) {
    $client = MockClient::fake(['https://cdn.example/*' => MockClient::response(null, 302, ['Location' => '/again'])]);

    $fetcher($client)->get('https://cdn.example/start');
})->throws(RuntimeException::class, 'too many redirects');

it('throws a RuntimeException on a redirect to no address', function () use ($fetcher) {
    $client = MockClient::fake(['https://cdn.example/a.js' => MockClient::response(null, 302, ['Location' => 'https://[bad'])]);

    $fetcher($client)->get('https://cdn.example/a.js');
})->throws(RuntimeException::class, 'a bad redirect');

it('throws on an error status', function () use ($fetcher) {
    $client = MockClient::fake(['https://cdn.example/missing.js' => MockClient::response('Not found', 404)]);

    $fetcher($client)->get('https://cdn.example/missing.js');
})->throws(RuntimeException::class, 'Download failed (404)');

it('posts JSON and gives the status and body', function () use ($fetcher) {
    $client = MockClient::fake(['https://hooks.example/form' => MockClient::response(['ok' => true], 201)]);

    $result = $fetcher($client)->postJson('https://hooks.example/form', ['name' => 'Árvíztűrő', 'url' => 'https://a.example/b']);

    expect($result->status)->toBe(201)->and($result->json())->toBe(['ok' => true]);
    $client
        ->assertMethod('POST')
        ->assertHeaderEquals('Content-Type', 'application/json; charset=utf-8')
        ->assertBodyContains('"url":"https:');
});

it('posts JSON with extra headers, and form fields', function () use ($fetcher) {
    $client = MockClient::fake(['https://api.example/verify' => MockClient::response(['success' => true])]);

    $fetcher($client)->postJson('https://api.example/verify', ['a' => 1], ['X-API-Key' => 'k']);
    $client->assertHeaderEquals('X-API-Key', 'k');

    $client = MockClient::fake(['https://api.example/verify' => MockClient::response(['success' => true])]);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    expect($fetcher($client)->postForm('https://api.example/verify', ['secret' => 's&t', 'response' => 'é'])->json())->toBe(['success' => true]);
    $client
        ->assertMethod('POST')
        ->assertHeaderEquals('Content-Type', 'application/x-www-form-urlencoded')
        ->assertBodyContains('secret=s%26t&response=%C3%A9');
});

it('reads a status Tempest has no case for as its class', function () use ($fetcher) {
    // 520 (Cloudflare): a server error, 500.
    $client = MockClient::fake(['https://hooks.example/form' => MockClient::response('', 520)]);

    expect($fetcher($client)->postJson('https://hooks.example/form', [])->status)->toBe(500);
});

it('gives status 0 instead of throwing when a POST cannot reach the server', function () {
    $offline = new class implements Psr\Http\Client\ClientInterface {
        public function sendRequest(Psr\Http\Message\RequestInterface $request): Psr\Http\Message\ResponseInterface
        {
            throw new GuzzleHttp\Exception\ConnectException('Connection timed out', $request);
        }
    };

    $fetcher = new TempestHttpFetcher(calls: $offline, downloads: $offline);

    expect($fetcher->postJson('https://hooks.example/form', [])->status)
        ->toBe(0)
        ->and(fn () => $fetcher->get('https://cdn.example/a.js'))
        ->toThrow(RuntimeException::class, 'Download failed (0)');
});
