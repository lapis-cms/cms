<?php

declare(strict_types=1);

use Lapis\Http\PageCache;
use Lapis\Middleware\RateLimit;
use Lapis\Routing\PageMiddleware;
use Tempest\Cache\Testing\CacheTester;
use Tempest\Clock\Clock;
use Tempest\Clock\MockClock;
use Tempest\DateTime\DateTime;
use Tempest\DateTime\Duration;
use Tempest\Http\Status;

it('applies the root middleware to every page', function () {
    $this->assertHeaderContains($this->visit('/'), 'X-Fixture-Root', 'yes');
    $this->assertHeaderContains($this->visit('/no-such-page'), 'X-Fixture-Root', 'yes');
});

it('collects middleware files from the root down', function () {
    $files = array_map(
        fn (string $f) => substr($f, strlen($this->paths->pages()) + 1),
        $this->container->get(PageMiddleware::class)->files('clients/contract/2026'),
    );

    expect($files)->toBe(['_middleware.php', 'clients/_middleware.php']);
});

it('asks for a password with BasicAuth', function () {
    $response = $this->visit('/clients')->assertStatus(Status::UNAUTHORIZED);

    $this->assertHeaderContains($response, 'WWW-Authenticate', 'Basic');
    $this->assertDontSeeText($response, 'Client area');
});

it('lets the right password through and runs the inherited middleware', function () {
    $response = $this->visit('/clients', headers: ['Authorization' => 'Basic ' . base64_encode('client:secret')])->assertOk();

    $this
        ->assertSeeText($response, 'Client area')
        ->assertHeaderContains($response, 'X-Robots-Tag', 'noindex')
        ->assertHeaderContains($response, 'X-Fixture-Root', 'yes');
});

it('rejects a wrong password', function () {
    $this->visit('/clients', headers: ['Authorization' => 'Basic ' . base64_encode('client:wrong')])->assertStatus(Status::UNAUTHORIZED);
});

it('never serves a protected page from the cache without the password', function () {
    $this->visit('/clients', headers: ['Authorization' => 'Basic ' . base64_encode('client:secret')])->assertOk();
    $this->assertNotCached('clients');

    // Even if a cache entry existed, BasicAuth runs before the page cache.
    $this->container->get(PageCache::class)->put('clients', '<p>cached</p>');
    $this->visit('/clients')->assertStatus(Status::UNAUTHORIZED);
});

it('sends guests to the login page with RequireEditor', function () {
    $this->visit('/internal')->assertRedirect('/_lapis/login?redirect=%2Finternal');

    $this->actingAsEditor();
    $response = $this->visit('/internal')->assertOk();

    $this->assertSeeText($response, 'Internal page')->assertHeaderContains($response, 'Content-Security-Policy', "default-src 'self'");
});

it('puts the site into maintenance, but not for editors', function () {
    $this->console->call('down --message="Updating."')->assertSuccess();

    $response = $this->visit('/contact')->assertStatus(Status::SERVICE_UNAVAILABLE);
    $this->assertSeeText($response, 'Updating.')->assertHeaderContains($response, 'Retry-After', '600');

    $this->actingAsEditor();
    $this->visit('/contact')->assertOk();

    $this->asGuest();
    $this->console->call('up')->assertSuccess();
    $this->visit('/contact')->assertOk();
});

it('lists middleware with the routes', function () {
    $this->console->call('routes')->assertSuccess()->assertContains('middleware: /clients/*');
});

it('applies path-keyed middleware only to that path', function () {
    $mw = $this->container->get(PageMiddleware::class);
    $classes = fn (string $path) => array_map(fn ($m) => $m instanceof Closure ? 'closure' : $m::class, $mw->for($path));

    expect($classes('limited'))
        ->toContain(RateLimit::class)
        ->and($classes('contact'))
        ->not->toContain(RateLimit::class)->and($classes('limited/below'))
        ->not->toContain(RateLimit::class);
});

it('skips inherited middleware with Skip', function () {
    $response = $this->visit('/clients/public')->assertOk();

    $this->assertSeeText($response, 'Public client page')
        ->assertHeaderContains($response, 'X-Robots-Tag', 'noindex'); // NoIndex still inherited

    $this->visit('/clients')->assertStatus(Status::UNAUTHORIZED);
});

it('does not cache pages with Cache(enabled: false)', function () {
    $this->visit('/time')->assertOk();
    $this->assertNotCached('time');

    $this->visit('/contact')->assertOk();
    $this->assertCached('contact');
});

it('expires cached pages after the ttl', function () {
    // Tempest's testing cache follows the container's clock.
    $clock = new MockClock(DateTime::now());
    $this->container->singleton(Clock::class, $clock);
    new CacheTester($this->container)->fake(PageCache::TAG);
    $this->container->unregister(PageCache::class);

    $first = (string) $this->visit('/fresh')->body;
    $this->assertCached('fresh');

    expect((string) $this->visit('/fresh')->body)->toBe($first);

    // Past the 60 second ttl.
    $clock->plus(Duration::seconds(120));

    $this->assertNotCached('fresh');
    expect((string) $this->visit('/fresh')->body)->not->toBe($first);
});

it('bypasses the cache for visitors with a given cookie', function () {
    $this->visit('/language', headers: ['Cookie' => 'lang=en'])->assertOk();
    $this->assertNotCached('language');

    $this->visit('/language')->assertOk();
    $this->assertCached('language');

    $response = $this->visit('/language', headers: ['Cookie' => 'theme=dark; lang=en']);
    expect($response->response->getHeader('X-Lapis-Cache'))->toBeNull();
});

it('rate limits by IP with RateLimit', function () {
    $this->http->fromIp('203.0.113.50');

    foreach (range(1, end: 3) as $i) {
        $this->assertHeaderContains($this->visit('/limited')->assertOk(), 'X-RateLimit-Remaining', (string) (3 - $i));
    }

    $response = $this->visit('/limited')->assertStatus(Status::TOO_MANY_REQUESTS);
    $this->assertHeaderContains($response, 'Retry-After', '');

    // Another visitor is not affected.
    $this->http->fromIp('203.0.113.51');
    $this->visit('/limited')->assertOk();
});
