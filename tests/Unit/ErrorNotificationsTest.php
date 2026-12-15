<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Lapis\Assets\TempestHttpFetcher;
use Lapis\ErrorNotifications;
use Lapis\LapisConfig;
use Lapis\SiteCodeWasInvalid;

it('is disabled by default with a 900s cooldown', function () {
    $config = new ErrorNotifications();

    expect($config->enabled())
        ->toBeFalse()
        ->and($config->to)
        ->toBeEmpty()
        ->and($config->webhook)
        ->toBeNull()
        ->and($config->cooldown)
        ->toBe(900);
});

it('normalizes and deduplicates single, comma-separated, and list recipients', function () {
    $fromCsv = new ErrorNotifications(to: ' ops@example.com , dev@example.com, ops@example.com , ', cooldown: 0);
    $fromList = new ErrorNotifications(to: ['a@example.com', ' b@example.com '], webhook: ' https://hooks.example.com/err ');

    expect($fromCsv->enabled())
        ->toBeTrue()
        ->and($fromCsv->to)
        ->toBe(['ops@example.com', 'dev@example.com'])
        ->and($fromCsv->cooldown)
        ->toBe(0)
        ->and($fromList->to)
        ->toBe(['a@example.com', 'b@example.com'])
        ->and($fromList->webhook)
        ->toBe('https://hooks.example.com/err');
});

it('rejects invalid recipient e-mail addresses', function (string|array $bad) {
    new ErrorNotifications(to: $bad);
})->with([
    'plain text' => ['not-an-email'],
    'second invalid in csv' => ['ops@example.com, invalid'],
    'empty item in array' => [['']],
    'non-string in array' => [[123]],
])->throws(SiteCodeWasInvalid::class);

it('rejects invalid webhook URLs', function (string $bad) {
    new ErrorNotifications(webhook: $bad);
})->with([
    'plain text' => ['not-a-url'],
    'relative path' => ['/hooks/errors'],
    'ftp scheme' => ['ftp://example.com/hook'],
    'missing host' => ['https://'],
    'control characters' => ["https://hooks.example.com/err\r\nX-Test: 1"],
])->throws(SiteCodeWasInvalid::class);

it('rejects negative cooldowns', function () {
    new ErrorNotifications(cooldown: -1);
})->throws(SiteCodeWasInvalid::class);

it('reads and validates configuration from environment variables', function () {
    $vars = [
        'TEST_ERR_TO' => 'ops@example.com, alerts@example.com',
        'TEST_ERR_WEBHOOK' => 'http://localhost:8080/errors',
        'TEST_ERR_COOLDOWN' => '300',
    ];

    foreach ($vars as $k => $v) {
        putenv("{$k}={$v}");
    }

    try {
        $config = ErrorNotifications::fromEnv('TEST_ERR_TO', 'TEST_ERR_WEBHOOK', 'TEST_ERR_COOLDOWN');

        expect($config->enabled())
            ->toBeTrue()
            ->and($config->to)
            ->toBe(['ops@example.com', 'alerts@example.com'])
            ->and($config->webhook)
            ->toBe('http://localhost:8080/errors')
            ->and($config->cooldown)
            ->toBe(300);
    } finally {
        foreach (array_keys($vars) as $k) {
            putenv($k);
        }
    }
});

it('rejects invalid environment values in fromEnv()', function (string $var, string $value) {
    putenv("{$var}={$value}");

    try {
        ErrorNotifications::fromEnv('TEST_BAD_TO', 'TEST_BAD_WEBHOOK', 'TEST_BAD_COOLDOWN');
    } finally {
        putenv($var);
    }
})->with([
    'boolean recipient' => ['TEST_BAD_TO', 'false'],
    'bad recipient' => ['TEST_BAD_TO', 'invalid'],
    'boolean webhook' => ['TEST_BAD_WEBHOOK', 'true'],
    'bad webhook' => ['TEST_BAD_WEBHOOK', 'ftp://bad.example/hook'],
    'non-numeric cooldown' => ['TEST_BAD_COOLDOWN', 'abc'],
    'negative cooldown' => ['TEST_BAD_COOLDOWN', '-10'],
    'boolean cooldown' => ['TEST_BAD_COOLDOWN', 'false'],
])->throws(SiteCodeWasInvalid::class);

it('resolves LapisConfig errorNotifications option cleanly', function () {
    putenv('ERROR_NOTIFY_TO=env@example.com');

    try {
        $fromNull = ErrorNotifications::resolve(new LapisConfig()->errorNotifications);
        $fromFalse = ErrorNotifications::resolve(new LapisConfig(errorNotifications: false)->errorNotifications);
        $explicit = ErrorNotifications::resolve(new LapisConfig(errorNotifications: new ErrorNotifications(to: 'cfg@example.com'))->errorNotifications);

        expect($fromNull->to)
            ->toBe(['env@example.com'])
            ->and($fromFalse->enabled())
            ->toBeFalse()
            ->and($explicit->to)
            ->toBe(['cfg@example.com']);
    } finally {
        putenv('ERROR_NOTIFY_TO');
    }
});

it('posts JSON webhook payloads via Guzzle without throwing on network or server errors', function () {
    $history = [];
    $mock = new MockHandler([
        new PsrResponse(200, ['Content-Type' => 'application/json'], '{"ok":true}'),
        new PsrResponse(500, [], 'Internal Server Error'),
        new ConnectException('Connection refused', new PsrRequest('POST', 'https://hooks.example.com/err')),
    ]);

    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $fetcher = new TempestHttpFetcher(calls: new Client(['handler' => $stack]));

    $payload = [
        'event' => 'error',
        'site' => 'Demo',
        'url' => 'https://example.test/boom',
        'exception' => RuntimeException::class,
        'message' => 'Boom',
        'file' => 'pages/boom.php',
        'line' => 12,
        'timestamp' => '2026-12-15T10:00:00+00:00',
        'text' => '[Demo] Error (https://example.test/boom): RuntimeException: Boom (pages/boom.php:12)',
    ];

    $first = $fetcher->postJson('https://hooks.example.com/err', $payload);
    $second = $fetcher->postJson('https://hooks.example.com/err', $payload);
    $third = $fetcher->postJson('https://hooks.example.com/err', $payload);

    expect($first->ok())
        ->toBeTrue()
        ->and($second->ok())
        ->toBeFalse()
        ->and($second->status)
        ->toBe(500)
        ->and($third->ok())
        ->toBeFalse()
        ->and($third->status)
        ->toBe(0)
        ->and($history)
        ->toHaveCount(3);

    $sentJson = json_decode((string) $history[0]['request']->getBody(), associative: true);
    expect($sentJson)->toBe($payload);
});
