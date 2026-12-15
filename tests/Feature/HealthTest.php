<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Events\DoctorChecking;
use Lapis\Middleware\Maintenance;
use Lapis\Paths;
use Tempest\EventBus\EventBus;
use Tempest\Http\Status;

beforeEach(function () {
    $this->container->get(Auth::class)->createUser('van@example.com', 'long-secret');
    putenv('LAPIS_API_KEY=health-key-0123456789');
});

afterEach(function () {
    putenv('LAPIS_API_KEY');
});

it('answers a healthy anonymous ping with the status only, never cached or indexed', function () {
    $response = $this->http->get('/up')->assertOk()->assertJson(['status' => 'ok']);

    expect($response->response->body)->toBe(['status' => 'ok']);
    $this->assertHeaderContains($response, 'Cache-Control', 'no-store');
    $this->assertHeaderContains($response, 'Cache-Control', 'no-cache');
    $this->assertHeaderContains($response, 'Cache-Control', 'must-revalidate');
    $this->assertHeaderContains($response, 'X-Robots-Tag', 'noindex');
    $this->assertHeaderContains($response, 'Content-Type', 'application/json');
});

it('gives the checks to a valid API key', function () {
    foreach (['Authorization' => 'Bearer health-key-0123456789', 'X-Api-Key' => 'health-key-0123456789'] as $name => $value) {
        $body = $this->http->get('/up', headers: [$name => $value])->assertOk()->response->body;

        expect($body['status'])
            ->toBe('ok')
            ->and($body['timestamp'])
            ->toBeString()
            ->and($body['checks'][0])
            ->toHaveKeys(['status', 'name', 'message'])
            ->and(array_column($body['checks'], 'name'))
            ->toContain('SIGNING_KEY');
    }
});

it('refuses a wrong API key with 401 and no details', function () {
    $response = $this->http->get('/up', headers: ['Authorization' => 'Bearer wrong-key-0123456789'])->assertStatus(Status::UNAUTHORIZED);

    expect($response->response->body)->toBe(['status' => 'unauthorized']);
    $this->assertHeaderContains($response, 'Cache-Control', 'no-store');
});

it('answers 503 when a check fails, and shows why only to a key', function () {
    $this->container->get(EventBus::class)->listen(fn (DoctorChecking $event) => $event->check('fail', 'Disk', '/secret/path is full'));

    $anonymous = $this->http->get('/up')->assertStatus(Status::SERVICE_UNAVAILABLE);
    expect($anonymous->response->body)->toBe(['status' => 'error']);

    $detailed = $this->http->get('/up', headers: ['Authorization' => 'Bearer health-key-0123456789'])->assertStatus(Status::SERVICE_UNAVAILABLE);
    $body = $detailed->response->body;
    expect($body['status'])->toBe('error')->and($body['checks'])->toContain(['status' => 'fail', 'name' => 'Disk', 'message' => '/secret/path is full']);
});

it('does not fail on warnings', function () {
    $this->container->get(EventBus::class)->listen(fn (DoctorChecking $event) => $event->check('warn', 'Tailwind', 'not built'));

    $this->http->get('/up')->assertOk();
});

it('reports maintenance as 503 without running the checks', function () {
    $flag = $this->container->get(Paths::class)->storage(Maintenance::FLAG);
    file_put_contents($flag, data: '{}');

    try {
        $response = $this->http->get('/up')->assertStatus(Status::SERVICE_UNAVAILABLE);
        expect($response->response->body)->toBe(['status' => 'maintenance']);
    } finally {
        unlink($flag);
    }
});
