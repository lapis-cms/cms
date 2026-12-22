<?php

declare(strict_types=1);

use Lapis\Auth\Role;
use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Lapis\SiteCodeWasInvalid;
use Lapis\Tests\Helpers;
use Lapis\Webhooks\Outbox;
use Lapis\Webhooks\Webhook;
use Tempest\DateTime\Duration;
use Tempest\Http\Status;

/*
 * Outgoing webhooks go through lapis_outbox: tried at once, retried with
 * backoff by webhooks:process, marked failed after max_attempts, and logged
 * for admins without their secrets.
 */

it('sends subscribed events and skips the others', function () {
    $http = $this->fakeHttp();
    $this->container->singleton(LapisConfig::class, new LapisConfig(webhooks: [
        new Webhook('https://hooks.example.com/content', events: ['content.published', 'data.changed']),
        new Webhook('https://hooks.example.com/all'),
        new Webhook('https://hooks.example.com/forms', events: ['form.submitted']),
    ]));

    $this->page('gone', 'Gone');
    $this->actingAsEditor();
    $this->api()->saveBlock('global', 'footer', 'New footer');
    $this->api()->publish()->assertOk();
    $this->table('products')->create(['name' => 'Widget']);
    $this->http->post('/_lapis/forms/contact', Helpers::formInput([...$this->formToken(), ...[]]), headers: [
        'Referer' => 'https://example.test/form-page',
        'Host' => 'example.test',
    ]);
    $pages = $this->container->get(PageRepository::class);
    $pages->restore($pages->trash('gone'));

    $rows = $this->container->get(Db::class)->all('SELECT event, url, status FROM lapis_outbox ORDER BY id');
    $byUrl = static fn (string $url): array => array_column(array_filter($rows, static fn (array $r): bool => $r['url'] === $url), 'event');

    expect($byUrl('https://hooks.example.com/content'))
        ->toBe(['content.published', 'data.changed'])
        ->and($byUrl('https://hooks.example.com/all'))
        ->toBe(['content.published', 'data.changed', 'form.submitted', 'page.trashed', 'page.restored'])
        ->and($byUrl('https://hooks.example.com/forms'))
        ->toBe(['form.submitted'])
        // The form's own webhook (forms/contact.php) goes through the outbox too.
        ->and($byUrl('https://hooks.example.com/lapis'))
        ->toBe(['form.submitted'])
        ->and(array_unique(array_column($rows, 'status')))
        ->toBe(['delivered'])
        ->and($http->posted)
        ->toHaveCount(count($rows));

    $data = array_values(array_filter($http->posted, static fn (array $p): bool => 'data.changed' === ($p['body']['event'] ?? null)))[0]['body']['data'];
    expect($data)->toMatchArray(['table' => 'products', 'change' => 'created'])->and($data['after']['name'])->toBe('Widget');
});

it('rejects a webhooks entry that is no Webhook', function () {
    expect(fn () => new LapisConfig(webhooks: ['https://hooks.example.com']))->toThrow(SiteCodeWasInvalid::class);
});

it('signs a delivery with the secret and names the event and the delivery', function () {
    $http = $this->fakeHttp();
    $key = 'made-up-key';
    $this->container->singleton(LapisConfig::class, new LapisConfig(webhooks: [new Webhook('https://hooks.example.com/signed', events: ['data.changed'], secret: $key)]));

    $this->table('products')->create(['name' => 'Ünicode/slash']);

    $post = $http->posted[0];
    $id = (int) $post['headers']['X-Lapis-Delivery'];
    $expected = 'sha256=' . hash_hmac('sha256', json_encode($post['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $key);

    expect($post['headers']['X-Lapis-Event'])
        ->toBe('data.changed')
        ->and($post['headers']['X-Lapis-Signature'])
        ->toBe($expected)
        ->and($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))
        ->toMatchArray(['status' => 'delivered', 'attempts' => 1, 'last_status' => 200, 'last_error' => null])
        ->and($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id])['delivered_at'])
        ->not->toBeNull();
});

it('does not sign without a secret', function () {
    $http = $this->fakeHttp();
    $id = $this->container->get(Outbox::class)->enqueue('content.published', 'https://hooks.example.com/plain', ['x' => 1]);

    expect($this->container->get(Outbox::class)->process())
        ->toBe(['delivered' => 1, 'retried' => 0, 'failed' => 0])
        ->and($http->posted[0]['headers'])
        ->toBe(['X-Lapis-Event' => 'content.published', 'X-Lapis-Delivery' => (string) $id]);
});

it('retries with exponential backoff, never early, and fails after max_attempts', function () {
    $clock = $this->clock('2026-12-15 10:00:00');
    $http = $this->fakeHttp()->respond('hooks.example.com/down', 'Bad gateway', status: 502);
    $id = $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/down', ['x' => 1], maxAttempts: 3);

    expect($this->container->get(Outbox::class)->process())
        ->toBe(['delivered' => 0, 'retried' => 1, 'failed' => 0])
        ->and($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))
        ->toMatchArray(['status' => 'pending', 'attempts' => 1, 'last_status' => 502, 'last_error' => 'HTTP 502: Bad gateway', 'next_attempt_at' => '2026-12-15 10:01:00']);

    // Not before next_attempt_at.
    $clock->plus(Duration::seconds(59));
    expect($this->container->get(Outbox::class)->process())->toBe(['delivered' => 0, 'retried' => 0, 'failed' => 0])->and($http->posted)->toHaveCount(1);

    $clock->plus(Duration::seconds(1));
    $this->container->get(Outbox::class)->process();
    expect($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))->toMatchArray(['attempts' => 2, 'next_attempt_at' => '2026-12-15 10:06:00']);

    $clock->plus(Duration::seconds(300));
    expect($this->container->get(Outbox::class)->process())
        ->toBe(['delivered' => 0, 'retried' => 0, 'failed' => 1])
        ->and($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))
        ->toMatchArray(['status' => 'failed', 'attempts' => 3, 'next_attempt_at' => null]);

    $clock->plus(Duration::seconds(86_400));
    expect($this->container->get(Outbox::class)->process()['failed'])->toBe(0)->and($http->posted)->toHaveCount(3);
});

it('counts a network error as a failed attempt', function () {
    $this->fakeHttp()->respond('hooks.example.com/*', '', status: 0);
    $id = $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/gone', []);

    $this->container->get(Outbox::class)->process();

    expect($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))
        ->toMatchArray(['status' => 'pending', 'attempts' => 1, 'last_status' => null])
        ->and($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id])['last_error'])
        ->toContain('network');
});

it('queues failed deliveries again with webhooks:retry', function () {
    $http = $this->fakeHttp()->respond('hooks.example.com/*', '', status: 500);
    $id = $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/x', ['x' => 1], maxAttempts: 1);
    $this->container->get(Outbox::class)->process();
    expect($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id])['status'])->toBe('failed');

    $this->console->call('webhooks:list --status=failed')->assertSuccess()->assertContains("#{$id} data.changed");
    $http->respond('hooks.example.com/*', 'ok');
    $this->console->call("webhooks:retry {$id}")->assertSuccess()->assertContains('1 failed');
    $this->console->call('webhooks:process')->assertSuccess()->assertContains('1 delivered');

    expect($this->container->get(Db::class)->first('SELECT * FROM lapis_outbox WHERE id = ?', [$id]))->toMatchArray([
        'status' => 'delivered',
        'attempts' => 1,
        'last_error' => null,
    ]);
});

it('prunes old delivered and failed deliveries, never pending ones', function () {
    $this->fakeHttp();
    $this->clock('2026-10-01 10:00:00');
    $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/a', []);
    $this->container->get(Outbox::class)->process();
    $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/b', []);
    $this->clock('2026-12-15 10:00:00');

    $this->console->call('webhooks:prune --days=30')->assertSuccess()->assertContains('1 old');

    expect(array_column($this->container->get(Outbox::class)->log(), 'url'))->toBe(['https://hooks.example.com/b']);
});

it('shows the delivery log to admins only, without secrets', function () {
    $this->fakeHttp();
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/x', ['x' => 1], secret: 'top-secret-value');

    $this->http->get('/_lapis/api/webhooks')->assertStatus(Status::UNAUTHORIZED);
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->http->get('/_lapis/api/webhooks')->assertStatus(Status::FORBIDDEN);
    $this->api()->post('webhooks/1/retry')->assertStatus(Status::FORBIDDEN);

    $this->actingAsEditor();
    $response = $this->http->get('/_lapis/api/webhooks', ['status' => 'pending'])->assertOk();

    expect($response->body['deliveries'])
        ->toHaveCount(1)
        ->and($response->body['deliveries'][0])
        ->not->toHaveKey('secret')->toMatchArray(['event' => 'data.changed', 'status' => 'pending'])->and(json_encode($response->body))
        ->not->toContain('top-secret-value')->and($this->http->get('/_lapis/api/webhooks', ['status' => 'failed'])->body['deliveries'])->toBeEmpty();
});

it('retries a failed delivery from the API at once', function () {
    $http = $this->fakeHttp()->respond('hooks.example.com/*', '', status: 500);
    $id = $this->container->get(Outbox::class)->enqueue('data.changed', 'https://hooks.example.com/x', ['x' => 1], maxAttempts: 1);
    $this->container->get(Outbox::class)->process();
    $this->actingAsEditor();

    $this->api()->post('webhooks/999/retry')->assertStatus(Status::NOT_FOUND);
    $http->respond('hooks.example.com/*', 'ok');
    $response = $this->api()->post("webhooks/{$id}/retry")->assertOk();

    expect($response->body['delivery'])
        ->toMatchArray(['id' => $id, 'status' => 'delivered'])
        ->not
        ->toHaveKey('secret')
        ->and($http->posted)
        ->toHaveCount(2);
    // Delivered: no longer retryable.
    $this->api()->post("webhooks/{$id}/retry")->assertStatus(Status::NOT_FOUND);
});
