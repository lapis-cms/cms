<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Lapis\Auth\Auth;
use Lapis\Console\UpdateChecker;
use Tempest\DateTime\Duration;

/**
 * @param list<Response|Throwable> $queue
 * @param list<array<string, mixed>> $history
 */
$mockClient = static function (array $queue, array &$history): Client {
    $mock = new MockHandler($queue);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));

    return new Client(['handler' => $stack]);
};

$metadata = static function (array $versions): Response {
    $entries = array_map(static fn (string $version): array => ['name' => UpdateChecker::PACKAGE, 'version' => $version], $versions);

    return new Response(
        200,
        ['Content-Type' => 'application/json'],
        (string) json_encode([
            'packages' => [UpdateChecker::PACKAGE => $entries],
        ]),
    );
};

$advisories = static fn (array $items = []): Response => new Response(
    200,
    ['Content-Type' => 'application/json'],
    (string) json_encode([
        'advisories' => [UpdateChecker::PACKAGE => $items],
    ]),
);

it('reports ok when lapis/cms is up to date', function () use ($mockClient, $metadata, $advisories) {
    $history = [];
    $client = $mockClient([
        $metadata(['1.1.0', '1.0.0']),
        $advisories(),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())
        ->toBe([['ok', 'Updates', 'lapis/cms 1.1.0 is up to date']])
        ->and($history)
        ->toHaveCount(2);
});

it('warns when a newer stable version is available and ignores pre-releases', function () use ($mockClient, $metadata, $advisories) {
    $history = [];
    $client = $mockClient([
        $metadata(['dev-main', '2.0.0-alpha.1', '2.0.0-RC1', '1.3.0-beta1', 'v1.2.0', '1.1.0', '1.x-dev']),
        $advisories(),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())->toBe([
        ['warn', 'Updates', 'lapis/cms 1.2.0 is available (running 1.1.0) – run composer update lapis/cms'],
    ]);
});

it('surfaces security advisories affecting the installed version and ignores unrelated ones', function () use ($mockClient, $metadata, $advisories) {
    $history = [];
    $client = $mockClient([
        $metadata(['1.2.0', '1.1.0']),
        $advisories([
            [
                'title' => 'XSS in block editor',
                'cve' => 'CVE-2026-12345',
                'affectedVersions' => '>=1.0.0,<1.2.0',
                'link' => 'https://github.com/lapis-cms/cms/security/advisories/GHSA-1111',
            ],
            [
                'title' => 'Old issue already fixed',
                'cve' => 'CVE-2025-99999',
                'affectedVersions' => '<1.0.5',
                'link' => 'https://github.com/lapis-cms/cms/security/advisories/GHSA-0000',
            ],
        ]),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())->toBe([
        ['warn', 'Updates',           'lapis/cms 1.2.0 is available (running 1.1.0) – run composer update lapis/cms'],
        ['fail', 'Security advisory', 'CVE-2026-12345: XSS in block editor (https://github.com/lapis-cms/cms/security/advisories/GHSA-1111)'],
    ]);
});

it('caches Packagist results for 24 hours and refreshes after expiry', function () use ($mockClient, $metadata, $advisories) {
    $clock = $this->clock('2026-06-01 12:00:00');

    $history = [];
    $client = $mockClient([
        $metadata(['1.1.0']),
        $advisories(),
        $metadata(['1.2.0', '1.1.0']),
        $advisories(),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    // First call hits Packagist (metadata + advisories) and writes storage/cache/update-check.json.
    expect($checker->checks())
        ->toBe([['ok', 'Updates', 'lapis/cms 1.1.0 is up to date']])
        ->and($history)
        ->toHaveCount(2)
        ->and($this->paths->cache(UpdateChecker::CACHE_FILE))
        ->toBeFile();

    // Second call within 24 hours uses cache and makes 0 additional HTTP requests.
    $clock->plus(Duration::hours(23));

    expect($checker->checks())
        ->toBe([['ok', 'Updates', 'lapis/cms 1.1.0 is up to date']])
        ->and($history)
        ->toHaveCount(2);

    // After 24 hours, cache is expired and Packagist is queried again.
    $clock->plus(Duration::hours(2));

    expect($checker->checks())
        ->toBe([
            ['warn', 'Updates', 'lapis/cms 1.2.0 is available (running 1.1.0) – run composer update lapis/cms'],
        ])
        ->and($history)
        ->toHaveCount(4);
});

it('degrades gracefully on network failure without throwing or caching errors', function () use ($mockClient) {
    $history = [];
    $client = $mockClient([
        new ConnectException('Connection timed out', new Request('GET', UpdateChecker::METADATA_URL)),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())
        ->toBe([['info', 'Updates', 'Could not check for updates']])
        ->and($this->paths->cache(UpdateChecker::CACHE_FILE))
        ->not->toBeFile();
});

it('degrades gracefully on invalid JSON and HTTP error responses', function () use ($mockClient) {
    $history = [];
    $client = $mockClient([
        new Response(200, ['Content-Type' => 'application/json'], '{not valid json'),
        new Response(503, [], 'Service Unavailable'),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())
        ->toBe([['info', 'Updates', 'Could not check for updates']])
        ->and($checker->checks())
        ->toBe([['info', 'Updates', 'Could not check for updates']]);
});

it('still returns version status when the security advisories endpoint fails', function () use ($mockClient, $metadata) {
    $history = [];
    $client = $mockClient([
        $metadata(['1.2.0', '1.1.0']),
        new ConnectException('Advisories timeout', new Request('GET', UpdateChecker::ADVISORIES_URL)),
    ], $history);

    $checker = new UpdateChecker($this->paths, $client, currentVersion: '1.1.0');

    expect($checker->checks())->toBe([
        ['warn', 'Updates', 'lapis/cms 1.2.0 is available (running 1.1.0) – run composer update lapis/cms'],
    ]);
});

it('skips live network checks by default in the testing environment', function () {
    $checker = new UpdateChecker($this->paths);

    expect($checker->isEnabled())
        ->toBeFalse()
        ->and($checker->checks())
        ->toBeEmpty();
});

it('integrates with ./lapis doctor for updates and security advisories', function () use ($mockClient, $metadata, $advisories) {
    $this->container->get(Auth::class)->createUser('admin@example.com', 'long-secret');

    $history = [];
    $client = $mockClient([
        $metadata(['1.2.0', '1.1.0']),
        $advisories([
            [
                'title' => 'Critical auth bypass',
                'cve' => 'CVE-2026-55555',
                'affectedVersions' => '>=1.0.0,<1.2.0',
                'link' => null,
            ],
        ]),
    ], $history);

    $this->container->singleton(UpdateChecker::class, new UpdateChecker($this->paths, $client, currentVersion: '1.1.0'));

    $this->console
        ->call('doctor')
        ->assertError()
        ->assertContains('lapis/cms 1.2.0 is available (running 1.1.0)')
        ->assertContains('CVE-2026-55555: Critical auth bypass');
});

it('matches Packagist affectedVersions constraints accurately', function (string $version, string $constraint, bool $expected) {
    expect(UpdateChecker::matchesConstraint($version, $constraint))->toBe($expected);
})->with([
    'inside range' => ['1.1.0', '>=1.0.0,<1.2.0', true],
    'at lower bound' => ['1.0.0', '>=1.0.0,<1.2.0', true],
    'at exclusive upper bound' => ['1.2.0', '>=1.0.0,<1.2.0', false],
    'or branch second match' => ['1.2.1', '>=1.0.0,<1.1.0|>=1.2.0,<1.2.3', true],
    'or branch neither match' => ['1.1.5', '>=1.0.0,<1.1.0|>=1.2.0,<1.2.3', false],
    'exact equality' => ['1.1.0', '=1.1.0', true],
    'v-prefixed version' => ['v1.1.0', '<=1.1.0', true],
    'empty constraint' => ['1.1.0', '', false],
]);
