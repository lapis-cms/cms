<?php

declare(strict_types=1);

use Tempest\Http\Status;

/*
 * A part of a page marked data-lapis-fragment is what htmx gets when it asks
 * for that element (HX-Target): the page renders as usual, with its page
 * function's result, and only that element goes back.
 */

$htmx = static fn (string $target) => ['HX-Request' => 'true', 'HX-Target' => $target];

it('answers an htmx POST with the marked part only', function () use ($htmx) {
    $html = (string) $this->http->post('/search', ['term' => 'abc'], headers: $htmx('results'))->assertOk()->body;

    expect(trim($html))
        ->toStartWith('<ul id="results"')
        ->toEndWith('</ul>')
        ->and($html)
        ->toContain('<li>ABC</li>')
        ->toContain('<li>cba</li>')
        ->not->toContain('<html')
        ->not->toContain('<h1>')
        ->not->toContain('Not a fragment');
});

it('answers the same POST without htmx with the whole page', function () {
    $html = (string) $this->http->post('/search', ['term' => 'abc'])->assertOk()->body;

    expect($html)->toContain('<h1>Search</h1>')->toContain('<li>ABC</li>')->toContain('Not a fragment');
});

it('gives the part with the errors, as a 422', function () use ($htmx) {
    $html = (string) $this->http->post('/search', ['term' => ''], headers: $htmx('results'))->assertStatus(Status::UNPROCESSABLE_CONTENT)->body;

    expect(trim($html))->toStartWith('<ul id="results"')->toContain('class="error"');
});

it('answers an htmx GET for the part too', function () {
    expect(trim((string) $this->htmx('/search', target: 'results')->assertOk()->body))->toStartWith('<ul id="results"');
});

it('gives the whole page for an element that is not marked, or not there', function (string $target) use ($htmx) {
    expect((string) $this->http->post('/search', ['term' => 'abc'], headers: $htmx($target))->assertOk()->body)->toContain('<h1>Search</h1>');
})->with(['note', 'nowhere']);

it('gives the whole page to a boosted link', function () {
    $html = (string) $this->visit('/search', headers: ['HX-Request' => 'true', 'HX-Boosted' => 'true', 'HX-Target' => 'results'])->assertOk()->body;

    expect($html)->toContain('<h1>Search</h1>');
});

it('gives an editor the part without the editor', function () use ($htmx) {
    $this->actingAsEditor();

    $html = (string) $this->http->post('/search', ['term' => 'abc'], headers: $htmx('results'))->assertOk()->body;

    expect(trim($html))->toStartWith('<ul id="results"')->not->toContain('lapis-editor')->not->toContain('<script');
});
