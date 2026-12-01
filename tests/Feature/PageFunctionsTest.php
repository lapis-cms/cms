<?php

declare(strict_types=1);

use Lapis\Data\Columns\Integer;
use Lapis\Data\DataValidationFailed;
use Lapis\Forms\Fields\Checkbox;
use Lapis\Forms\Fields\Text;
use Tempest\Http\Status;

use function Lapis\validate;

it('runs a #[Get] loader for the template', function () {
    $this->assertSeeText($this->visit('/welcome')->assertOk(), 'Hello, guest!');
    $this->assertSeeText($this->visit('/welcome', ['name' => 'Anna']), 'Hello, Anna!');
});

it('handles the form of the page with its #[Post] function', function () {
    $this->http->post('/welcome', ['name' => 'Bella'])->assertRedirect('/welcome?name=Bella');

    // An array result re-renders the page with it, and with the loader's data.
    $response = $this->http->post('/welcome', ['name' => ''])->assertOk();
    $this->assertSeeText($response, 'Enter your name.')->assertSeeText($response, 'Hello, guest!');
});

it('applies the function\'s own middleware', function () {
    $this->http->fromIp('203.0.113.70');

    foreach (range(1, end: 3) as $_) {
        $this->http->post('/welcome', ['name' => '']);
    }

    $this->http->post('/welcome', ['name' => ''])->assertStatus(Status::TOO_MANY_REQUESTS);
    $this->visit('/welcome')->assertOk(); // GET has no such limit
});

it('blocks cross-site posts unless the function allows them', function () {
    $this->http->post('/welcome', ['name' => 'X'], headers: ['Sec-Fetch-Site' => 'cross-site'])->assertStatus(Status::FORBIDDEN);
    $this->http->withoutSecFetchHeaders()->post('/welcome', ['name' => 'X'])->assertStatus(Status::FORBIDDEN);

    // The webhook is #[CrossSite]: servers send no Sec-Fetch headers.
    $this->http
        ->withoutSecFetchHeaders()
        ->post('/webhook/stripe', ['event' => 'paid'], headers: ['Content-Type' => 'application/json'])
        ->assertOk()
        ->assertJsonContains(['received' => 'stripe', 'event' => 'paid']);
});

it('answers 405 with Allow for methods a file does not handle', function () {
    $response = $this->http->delete('/welcome')->assertStatus(Status::METHOD_NOT_ALLOWED);
    $this->assertHeaderContains($response, 'Allow', 'POST')->assertHeaderContains($response, 'Allow', 'GET');

    $this->http->post('/contact')->assertStatus(Status::METHOD_NOT_ALLOWED); // a plain template
    $this->visit('/webhook/stripe')->assertStatus(Status::METHOD_NOT_ALLOWED); // POST only
});

it('serves route files: JSON, custom responses, parameters without page records', function () {
    $this->table('products')->create(['name' => 'Pass', 'price' => 55_000]);
    $this->table('products')->create(['name' => 'Single', 'price' => 12_000]);

    $this
        ->visit('/api/products')
        ->assertOk()
        ->assertJsonContains(['items' => [['name' => 'Single', 'price' => 12_000], ['name' => 'Pass', 'price' => 55_000]]]);

    $feed = $this->visit('/feed.xml')->assertOk();
    $this->assertHeaderContains($feed, 'Content-Type', 'application/rss+xml');
    expect((string) $feed->body)->toContain('<title>Test site</title>');

    // Route files are never put into the page cache.
    $this->assertNotCached('api/products');
});

it('lists route files with the routes, and keeps them out of the sitemap', function () {
    $this->console
        ->call('routes')
        ->assertSuccess()
        ->assertContains('webhook/[source]  (route file)')
        ->assertContains('feed.xml  (route file)')
        ->assertContains('welcome  GET POST')
        ->assertContains('webhook/[source]  (route file)  POST')
        ->assertContains('products/[slug]  (loader)  GET');

    expect((string) $this->visit('/sitemap.xml')->body)->not->toContain('feed.xml')->not->toContain('api/products')->toContain('/welcome</loc>');
});

it('serves a page per record from a loader, without page records', function () {
    $this->table('products')->create(['name' => 'Pass (5 sessions)', 'price' => 55_000, 'description' => '<p>Five sessions, within six months.</p>']);
    $this->table('products')->create(['name' => 'Hidden', 'available' => false]);

    $response = $this->visit('/products/pass-5-sessions')->assertOk();
    $this
        ->assertSeeText($response, '55000 EUR')
        ->assertSeeText($response, '<title>Pass (5 sessions) – Test site</title>')
        ->assertSeeText($response, 'content="Five sessions, within six months."');

    $this->visit('/products/hidden')->assertNotFound();
    $this->visit('/products/no-such-page')->assertNotFound();
});

it('caches a loader until its table changes', function () {
    $product = $this->table('products')->create(['name' => 'Single', 'price' => 12_000]);
    $this->actingAsEditor(); // no page cache: only the loader cache

    $this->assertSeeText($this->visit('/products/single'), '12000 EUR');

    // Changed behind Lapis's back (no DataChanged event): the cached result stays.
    $this->container->get(Lapis\Database\Db::class)->run('UPDATE data_products SET price = 99 WHERE id = ?', [$product['id']]);
    $this->assertSeeText($this->visit('/products/single'), '12000 EUR');

    // Through the table: the loader runs again.
    $this->table('products')->update($product['id'], ['price' => 13_000]);
    $this->assertSeeText($this->visit('/products/single'), '13000 EUR');
});

it('lists data-driven pages in the sitemap with #[Paths]', function () {
    $this->table('products')->create(['name' => 'Single']);
    $this->table('products')->create(['name' => 'Hidden', 'available' => false]);

    $xml = (string) $this->visit('/sitemap.xml')->body;

    expect($xml)->toContain('/products/single</loc><lastmod>' . gmdate('Y-m-d'))->not->toContain('hidden');
});

it('verifies webhook signatures', function () {
    $body = '{"event":"paid"}';
    $sign = fn (#[SensitiveParameter] string $secret) => 'sha256=' . hash_hmac('sha256', $body, $secret);

    $this->http
        ->withoutSecFetchHeaders()
        ->post('/webhook/signed', $body, headers: ['Content-Type' => 'application/json', 'X-Hub-Signature-256' => $sign('testkey')])
        ->assertOk()
        ->assertJsonContains(['ok' => true]);
    $this->http
        ->withoutSecFetchHeaders()
        ->post('/webhook/signed', $body, headers: ['Content-Type' => 'application/json', 'X-Hub-Signature-256' => $sign('hamis')])
        ->assertStatus(Status::FORBIDDEN);
    $this->http->withoutSecFetchHeaders()->post('/webhook/signed', $body, headers: ['Content-Type' => 'application/json'])->assertStatus(Status::FORBIDDEN);
});

it('renders the page again with $errors and $old when validate() fails', function () {
    $response = $this->http->post('/signup', ['name' => 'Anna', 'email' => 'not-an-email'])->assertStatus(Status::UNPROCESSABLE_CONTENT);

    $this->assertSeeText($response, 'This does not look like a valid e-mail address.');
    $this->assertSeeText($response, 'Sign up (3 places)'); // the loader ran too
    $response->assertSee('value="Anna"')->assertSee('value="not-an-email"')->assertNotSee('field-error name');

    $this->http->post('/signup', ['name' => '  Anna  ', 'email' => 'anna@example.com'])->assertRedirect('/signup?ok=Anna');
});

it('answers 422 JSON with errors by field from a route file or for a JSON request', function () {
    $this->http
        ->post('/api/signup', ['newsletter' => 'on'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJson(['ok' => false, 'error' => 'Please check the fields marked in red.', 'errors' => ['name' => 'Required field.']]);

    expect($this->http->post('/api/signup', ['name' => 'Bella', 'newsletter' => '1'])->assertOk()->body)
        ->toBe(['ok' => true, 'values' => ['name' => 'Bella', 'newsletter' => true]]);

    $this->http
        ->post('/signup', ['email' => 'x'], headers: ['Accept' => 'application/json'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT)
        ->assertJsonContains(['errors' => ['name' => 'Please fill in this field.', 'email' => 'This does not look like a valid e-mail address.']]);
});

it('lets programs call a function with an API key', function () {
    putenv('SHOP_API_KEY=old-key-0123456789,uj-key-0123456789abc');

    try {
        // POST: this site's pages need no key, other callers do.
        $this->http->post('/api/orders', ['name' => 'Anna'])->assertOk();
        $this->http
            ->post('/api/orders', ['name' => 'Anna'], headers: ['Sec-Fetch-Site' => 'cross-site'])
            ->assertStatus(Status::UNAUTHORIZED)
            ->assertHasHeader('WWW-Authenticate')
            ->assertJson(['ok' => false, 'error' => 'An API key is required.']);
        $this->http
            ->post('/api/orders', ['name' => 'Anna'], headers: ['Sec-Fetch-Site' => 'cross-site', 'X-Api-Key' => 'wrong-key-0123456789'])
            ->assertStatus(Status::UNAUTHORIZED)
            ->assertJson(['ok' => false, 'error' => 'Invalid API key.']);
        $this->http
            ->post('/api/orders', ['name' => 'Anna'], headers: ['Sec-Fetch-Site' => 'cross-site', 'Authorization' => 'Bearer uj-key-0123456789abc'])
            ->assertOk()
            ->assertJson(['ok' => true, 'name' => 'Anna'])
            ->assertHeaderContains('Cache-Control', 'private, no-store');
        $this->http->post('/api/orders', [], headers: ['Sec-Fetch-Site' => 'cross-site', 'X-Api-Key' => 'old-key-0123456789'])->assertOk();

        // GET with browser: false: the key is needed even from this site.
        $this->http->get('/api/orders')->assertStatus(Status::UNAUTHORIZED);
        $this->http
            ->get('/api/orders', headers: ['X-Api-Key' => 'old-key-0123456789'])
            ->assertOk()
            ->assertJson(['items' => ['apple']]);

        // A short key in .env never matches.
        putenv('SHOP_API_KEY=short');
        $this->http->get('/api/orders', headers: ['X-Api-Key' => 'short'])->assertStatus(Status::UNAUTHORIZED);
    } finally {
        putenv('SHOP_API_KEY');
    }
});

it('validates with form fields and data columns, also mixed', function () {
    $values = validate(['name' => ' Anna ', 'age' => '7', 'agree' => 'on'], [
        'name' => new Text('Name', required: true),
        'age' => new Integer('Age'),
        'agree' => new Checkbox('Agree', required: true),
    ]);

    expect($values)->toBe(['name' => 'Anna', 'age' => 7, 'agree' => true]);

    try {
        validate(['age' => 'x'], [
            'name' => new Text('Name', required: true),
            'age' => new Integer('Age'),
        ]);
        $this->fail('No exception');
    } catch (DataValidationFailed $failure) {
        expect(array_keys($failure->errors))->toBe(['name', 'age']);
    }
});
