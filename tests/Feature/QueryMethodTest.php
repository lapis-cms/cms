<?php

declare(strict_types=1);

use Lapis\Tests\Helpers;
use Tempest\Http\Status;

it('answers QUERY with a #[Query] function in a route file', function () {
    $this->http
        ->query('/api/search', ['prefix' => 'ap'], headers: Helpers::JSON)
        ->assertOk()
        ->assertJson(['results' => ['apple', 'apricot']]);

    $this->http->get('/api/search')->assertStatus(Status::METHOD_NOT_ALLOWED)->assertHeaderContains('Allow', 'QUERY');
});

it('re-renders a template with what its #[Query] function returns', function () {
    $this->assertSeeText($this->http->query('/finder', ['term' => 'kiwi'], headers: Helpers::JSON)->assertOk(), 'Found: KIWI');
    $this->assertDontSeeText($this->visit('/finder')->assertOk(), 'Found:');
});

it('does not cross-site check QUERY, it is read-only', function () {
    $this->http
        ->query('/api/search', ['prefix' => 'b'], headers: [...Helpers::JSON, 'Sec-Fetch-Site' => 'cross-site'])
        ->assertOk()
        ->assertJson(['results' => ['banana']]);
});

it('needs a Content-Type, as the QUERY method requires', function () {
    $this->http->query('/api/search', ['prefix' => 'ap'])->assertStatus(Status::BAD_REQUEST);
});

it('never puts a QUERY answer into the page cache', function () {
    $this->http->query('/finder', ['term' => 'kiwi'], headers: Helpers::JSON)->assertOk();

    $this->assertDontSeeText($this->visit('/finder'), 'Found:');
});

it('lists QUERY among the allowed methods of OPTIONS', function () {
    $this->http->options('/api/search')->assertStatus(Status::NO_CONTENT)->assertHeaderContains('Allow', 'QUERY, OPTIONS');
});
