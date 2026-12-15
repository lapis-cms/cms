<?php

declare(strict_types=1);

use Lapis\Data\DataValidationFailed;
use Lapis\Events\DataChanged;
use Lapis\Events\DataSaving;
use Lapis\Events\FormSubmitting;
use Lapis\Forms\Submissions;
use Lapis\Tests\Helpers;
use Tempest\EventBus\EventBus;

$post = fn () => $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: [
    'Referer' => 'https://example.test/form-page',
    'Host' => 'example.test',
]);

it('lets FormSubmitting reject a submission: nothing stored or sent', function () use ($post) {
    $mail = $this->fakeMail();
    $http = $this->fakeHttp();
    $this->container->get(EventBus::class)->listen(function (FormSubmitting $event): void {
        expect($event->form)->toBe('contact')->and($event->values['email'])->toBe('user@example.com');
        $event->fail('Known already.', 'email');
        $event->fail('Not today.');
    });

    Closure::bind($post, $this, $this::class)()->assertRedirect('/form-page?form=contact#form-contact');
    $html = html_entity_decode((string) $this->visit('/form-page', ['form' => 'contact'])->body);

    expect($html)->toContain('Known already.')->toContain('Not today.');
    expect($this->container->get(Submissions::class)->list('contact'))->toBeEmpty();
    expect($mail->sent)->toBeEmpty()->and($http->posted)->toBeEmpty();
});

it('proceeds when FormSubmitting does not fail', function () use ($post) {
    $mail = $this->fakeMail();
    $seen = 0;
    $this->container->get(EventBus::class)->listen(function (FormSubmitting $event) use (&$seen): void {
        $seen++;
    });

    Closure::bind($post, $this, $this::class)();

    expect($seen)->toBe(1)->and($this->container->get(Submissions::class)->list('contact'))->toHaveCount(1)->and($mail->sent)->toHaveCount(1);
});

it('lets DataSaving abort a create and an update', function () {
    $products = $this->table('products');
    $record = $products->create(['name' => 'Keep']);
    $actions = [];
    $this->container->get(EventBus::class)->listen(function (DataSaving $event) use (&$actions): void {
        $actions[] = [$event->action, $event->values['name'] ?? null, $event->before['name'] ?? null];
        $event->fail('Nope.', 'name');
    });

    expect(fn () => $products->create(['name' => 'New']))->toThrow(DataValidationFailed::class);
    expect(fn () => $products->update($record['id'], ['name' => 'Changed']))->toThrow(DataValidationFailed::class);

    expect($actions)->toBe([
        ['created', 'New',     null],
        ['updated', 'Changed', 'Keep'],
    ]);
    expect($products->count())->toBe(1)->and($products->find($record['id'])['name'])->toBe('Keep');
});

it('answers the Data API with 422 and the messages', function () {
    $this->actingAsEditor();
    $this->container->get(EventBus::class)->listen(function (DataSaving $event): void {
        $event->fail('Price is off.', 'price');
        $event->fail('Rejected.');
    });

    $response = $this->api()->post('data/save', ['table' => 'products', 'values' => ['name' => 'X']]);

    expect($response->status->value)->toBe(422);
    expect($response->body)->toMatchArray(['error' => 'Rejected.', 'errors' => ['price' => 'Price is off.', '_' => 'Rejected.']]);
    expect($this->table('products')->count())->toBe(0);
});

it('gives DataChanged the old and new values', function () {
    $changes = [];
    $this->container->get(EventBus::class)->listen(function (DataChanged $event) use (&$changes): void {
        $changes[] = [$event->change, $event->before['name'] ?? null, $event->after['name'] ?? null];
    });
    $products = $this->table('products');

    $record = $products->create(['name' => 'One']);
    $products->update($record['id'], ['name' => 'Two']);
    $products->delete($record['id']);

    expect($changes)->toBe([
        ['created', null,  'One'],
        ['updated', 'One', 'Two'],
        ['deleted', 'Two', null],
    ]);
});
