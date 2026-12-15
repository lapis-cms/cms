<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Lapis\Assets\HttpFetcher;
use Lapis\Assets\TempestHttpFetcher;
use Lapis\Database\Db;
use Lapis\ErrorNotifications;
use Lapis\Kernel\Configuration;
use Lapis\Kernel\DiscoveryLocations;
use Lapis\Paths;
use Lapis\SiteCodeWasInvalid;
use Lapis\Support\QuietExceptionReporter;
use Tempest\Auth\Exceptions\AccessWasDenied;
use Tempest\Container\GenericContainer;
use Tempest\Core\Exceptions\ExceptionProcessor;
use Tempest\Core\FrameworkKernel;
use Tempest\Database\Connection\Connection;
use Tempest\DateTime\Duration;
use Tempest\Http\GenericRequest;
use Tempest\Http\GenericResponse;
use Tempest\Http\HttpRequestFailed;
use Tempest\Http\Method;
use Tempest\Http\Request;
use Tempest\Http\Status;
use Tempest\Validation\Exceptions\ValidationFailed;

it('sends nothing by default when no recipient or webhook is configured', function () {
    $mail = $this->fakeMail();
    $http = $this->fakeHttp();
    $this->exceptions->allowProcessing();

    $this->container->get(ExceptionProcessor::class)->process(new RuntimeException('Silent boom'));

    expect($mail->sent)
        ->toBeEmpty()
        ->and($http->posted)
        ->toBeEmpty()
        ->and($this->container->get(Db::class)->value('SELECT COUNT(*) FROM rate_limits'))
        ->toBe(0);
});

it('validates error notification env vars cleanly at boot', function (string $var, string $value) {
    $previous = GenericContainer::instance();
    putenv("{$var}={$value}");

    try {
        $paths = new Paths($this->paths->root, $this->paths->storage());
        $kernel = FrameworkKernel::boot(
            root: $this->root,
            discoveryLocations: DiscoveryLocations::of($paths, $this->root),
            internalStorage: $this->internalStorage,
        );
        Configuration::apply($kernel->container, $paths);
    } finally {
        putenv($var);
        GenericContainer::setInstance($previous);
    }
})->with([
    'invalid email' => ['ERROR_NOTIFY_TO', 'not-an-email'],
    'invalid webhook' => ['ERROR_NOTIFY_WEBHOOK', 'not-a-url'],
    'invalid cooldown' => ['ERROR_NOTIFY_COOLDOWN', 'invalid'],
])->throws(SiteCodeWasInvalid::class);

it('loads valid error notification settings from env at boot', function () {
    $previous = GenericContainer::instance();
    putenv('ERROR_NOTIFY_TO=ops@example.com, dev@example.com');
    putenv('ERROR_NOTIFY_WEBHOOK=https://hooks.example.com/boot');
    putenv('ERROR_NOTIFY_COOLDOWN=120');
    $booted = null;

    try {
        $paths = new Paths($this->paths->root, $this->paths->storage());
        $booted = FrameworkKernel::boot(
            root: $this->root,
            discoveryLocations: DiscoveryLocations::of($paths, $this->root),
            internalStorage: $this->internalStorage,
        );
        Configuration::apply($booted->container, $paths);

        $resolved = $booted->container->get(ErrorNotifications::class);
        expect($resolved->to)
            ->toBe(['ops@example.com', 'dev@example.com'])
            ->and($resolved->webhook)
            ->toBe('https://hooks.example.com/boot')
            ->and($resolved->cooldown)
            ->toBe(120);
    } finally {
        if ($booted instanceof FrameworkKernel && $booted->container->has(Connection::class)) {
            $booted->container->get(Connection::class)->close();
        }
        putenv('ERROR_NOTIFY_TO');
        putenv('ERROR_NOTIFY_WEBHOOK');
        putenv('ERROR_NOTIFY_COOLDOWN');
        GenericContainer::setInstance($previous);
    }
});

it('sends e-mail and webhook notifications for uncaught exceptions and 5xx errors', function () {
    $this->clock('2026-12-15 10:00:00');
    $mail = $this->fakeMail('https://example.test');
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: ['ops@example.com', 'dev@example.com'], webhook: 'https://hooks.example.com/alerts'),
    );
    $this->container->singleton(Request::class, new GenericRequest(Method::GET, '/broken-page?token=secret-query-token'));
    $this->exceptions->allowProcessing();

    $line = __LINE__ + 1;
    $this->container->get(ExceptionProcessor::class)->process(new RuntimeException('Database <oops>'));

    expect($mail->sent)->toHaveCount(1);
    $email = $mail->sent[0];
    expect($email->subject)
        ->toBe('[Test site] Error: RuntimeException')
        ->and($email->to)
        ->toBe(['ops@example.com', 'dev@example.com'])
        ->and($email->text)
        ->toContain('Database <oops>')
        ->toContain('https://example.test/broken-page')
        ->toContain('2026-12-15T10:00:00+00:00')
        ->not->toContain('secret-query-token')->and($email->html)->toContain('Database &lt;oops&gt;')
        ->not->toContain('secret-query-token');

    expect($http->posted)->toHaveCount(1);
    $post = $http->posted[0];
    expect($post['url'])
        ->toBe('https://hooks.example.com/alerts')
        ->and($post['body'])
        ->toMatchArray([
            'event' => 'error',
            'site' => 'Test site',
            'url' => 'https://example.test/broken-page',
            'exception' => RuntimeException::class,
            'message' => 'Database <oops>',
            'file' => __FILE__,
            'line' => $line,
            'timestamp' => '2026-12-15T10:00:00+00:00',
        ])
        ->and($post['body']['text'])
        ->toContain('[Test site] Error (https://example.test/broken-page): RuntimeException: Database <oops>');
});

it('formats 5xx HttpRequestFailed responses cleanly and skips 4xx, maintenance, and notices', function () {
    $mail = $this->fakeMail('https://example.test');
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/alerts', cooldown: 0),
    );
    $this->exceptions->allowProcessing();

    $processor = $this->container->get(ExceptionProcessor::class);

    // Ignored: 4xx client errors, maintenance 503, and PHP notices/deprecations.
    $processor->process(new HttpRequestFailed(Status::NOT_FOUND));
    $processor->process(new HttpRequestFailed(Status::FORBIDDEN));
    $processor->process(new HttpRequestFailed(Status::UNPROCESSABLE_CONTENT));
    $processor->process(new ValidationFailed([], new stdClass()));
    $processor->process(new AccessWasDenied(Tempest\Auth\AccessControl\AccessDecision::denied()));
    $processor->process(new ErrorException('Deprecated call', 0, E_DEPRECATED, __FILE__, __LINE__));
    $processor->process(new ErrorException('Notice', 0, E_NOTICE, __FILE__, __LINE__));

    $this->console->call('down')->assertSuccess();
    $maintenance = $this->visit('/contact')->assertStatus(Status::SERVICE_UNAVAILABLE);
    expect($maintenance->throwable)->not->toBeNull();
    $processor->process($maintenance->throwable);
    $this->console->call('up')->assertSuccess();

    expect($mail->sent)->toBeEmpty()->and($http->posted)->toBeEmpty();

    // Reported: 5xx HttpRequestFailed and E_WARNING ErrorException.
    $processor->process(new HttpRequestFailed(Status::INTERNAL_SERVER_ERROR, cause: new GenericResponse(Status::INTERNAL_SERVER_ERROR)));
    $processor->process(new ErrorException('Warning problem', 0, E_WARNING, __FILE__, __LINE__));

    expect($mail->sent)
        ->toHaveCount(2)
        ->and($http->posted)
        ->toHaveCount(2)
        ->and($http->posted[0]['body']['message'])
        ->toBe('HTTP 500 Internal Server Error')
        ->and($http->posted[1]['body']['message'])
        ->toBe('Warning problem');
});

it('skips mail cleanly when mail transport is not configured while still sending webhook', function () {
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/alerts'),
    );
    $this->exceptions->allowProcessing();

    $this->container->get(ExceptionProcessor::class)->process(new RuntimeException('Webhook only'));

    expect($http->posted)->toHaveCount(1)->and($http->posted[0]['body']['message'])->toBe('Webhook only');
});

it('deduplicates and throttles identical errors within cooldown while allowing distinct or expired errors', function () {
    $clock = $this->clock('2026-12-15 10:00:00');
    $mail = $this->fakeMail();
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/alerts', cooldown: 900),
    );
    $this->exceptions->allowProcessing();

    $processor = $this->container->get(ExceptionProcessor::class);
    $throwFirst = static fn (): RuntimeException => new RuntimeException('Same failure');
    $throwSecond = static fn (): LogicException => new LogicException('Different failure');

    // First occurrence sends.
    $processor->process($throwFirst());
    expect($mail->sent)->toHaveCount(1)->and($http->posted)->toHaveCount(1);

    // Repeat within the 900s window is suppressed.
    $clock->plus(Duration::seconds(300));
    $processor->process($throwFirst());
    expect($mail->sent)->toHaveCount(1)->and($http->posted)->toHaveCount(1);

    // Different exception fires immediately.
    $processor->process($throwSecond());
    expect($mail->sent)->toHaveCount(2)->and($http->posted)->toHaveCount(2);

    // After the 900s cooldown window elapses, the first exception fires again.
    $clock->plus(Duration::seconds(600));
    $processor->process($throwFirst());
    expect($mail->sent)->toHaveCount(3)->and($http->posted)->toHaveCount(3);
});

it('never crashes when mail or webhook transport fails', function () {
    $this->clock('2026-12-15 10:00:00');
    $mail = $this->fakeMail();
    $mail->shouldFail();

    $history = [];
    $mock = new MockHandler([
        new PsrResponse(500, [], 'Down'),
        new ConnectException('Timed out', new PsrRequest('POST', 'https://hooks.example.com/secret-path/token-123')),
    ]);
    $stack = HandlerStack::create($mock);
    $stack->push(Middleware::history($history));
    $this->container->singleton(HttpFetcher::class, new TempestHttpFetcher(calls: new Client(['handler' => $stack])));
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/secret-path/token-123', cooldown: 0),
    );
    $this->exceptions->allowProcessing();

    $reporter = $this->container->get(QuietExceptionReporter::class);
    $reporter->report(new RuntimeException('App failure'));
    $reporter->report(new RuntimeException('App failure 2'));

    expect($history)->toHaveCount(2);

    $logFile = glob($this->paths->logs('lapis*.log'))[0] ?? '';
    expect($logFile)->toBeFile();
    $log = (string) file_get_contents($logFile);
    expect($log)
        ->toContain('Error notification e-mail failed')
        ->toContain('Error notification webhook (hooks.example.com) answered 500')
        ->toContain('Error notification webhook (hooks.example.com) answered 0')
        ->not->toContain('secret-path/token-123');
});

it('falls back safely when database rate limiter and settings are unavailable', function () {
    $clock = $this->clock('2026-12-15 10:00:00');
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(webhook: 'https://hooks.example.com/outage', cooldown: 900),
    );
    $this->exceptions->allowProcessing();

    $db = $this->container->get(Db::class);
    $db->run('DROP TABLE rate_limits');
    $db->run('DROP TABLE settings');

    $thrower = static fn (): RuntimeException => new RuntimeException('DB gone');
    $processor = $this->container->get(ExceptionProcessor::class);
    $processor->process($thrower());
    $processor->process($thrower()); // suppressed by cache-file fallback

    expect($http->posted)
        ->toHaveCount(1)
        ->and($http->posted[0]['body']['site'])
        ->toBe('Lapis');

    $clock->plus(Duration::seconds(900));
    $processor->process($thrower());
    expect($http->posted)->toHaveCount(2);
});

it('scrubs credentials, sensitive query values, and bearer tokens from exception messages', function () {
    $mail = $this->fakeMail('https://example.test');
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/alerts'),
    );
    $this->exceptions->allowProcessing();

    $message = 'Failed calling https://admin:super-secret@api.example.com/sync?api_key=xyz987&page=1 with Bearer tok_secret_value';
    $this->container->get(ExceptionProcessor::class)->process(new RuntimeException($message));

    expect($http->posted[0]['body']['message'])
        ->not->toContain('super-secret')
        ->not->toContain('xyz987')
        ->not->toContain('tok_secret_value')->toContain('https://***:***@api.example.com/sync?api_key=***&page=1')->toContain('Bearer ***')->and($mail->sent[0]->text)
        ->not->toContain('super-secret')
        ->not->toContain('xyz987')
        ->not->toContain('tok_secret_value');
});

it('notifies on failed backup:daily with throttling and still exits with error', function () {
    $clock = $this->clock('2026-12-15 10:00:00');
    $mail = $this->fakeMail('https://example.test');
    $http = $this->fakeHttp();
    $this->container->singleton(
        ErrorNotifications::class,
        new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.example.com/backups', cooldown: 900),
    );

    // Block storage/backups directory creation so BackupService::create() fails across all DB dialects.
    file_put_contents($this->paths->storage('backups'), data: 'not-a-directory');

    $this->console->call('backup:daily')->assertError()->assertContains('The backup failed:');

    expect($mail->sent)->toHaveCount(1);
    expect($mail->sent[0]->subject)->toBe('[Test site] Daily backup failed');
    expect($mail->sent[0]->text)
        ->toContain('The scheduled daily backup failed on Test site.')
        ->not->toContain('URL:');

    expect($http->posted)->toHaveCount(1);
    expect($http->posted[0]['body'])->toMatchArray([
        'event' => 'backup.failed',
        'site' => 'Test site',
        'url' => null,
        'timestamp' => '2026-12-15T10:00:00+00:00',
    ]);
    expect($http->posted[0]['body']['text'])->toContain('[Test site] Daily backup failed:');

    // Repeated failure inside cooldown still exits with error and suppresses duplicate alerts.
    $clock->plus(Duration::seconds(300));
    $this->console->call('backup:daily')->assertError();
    expect($mail->sent)->toHaveCount(1)->and($http->posted)->toHaveCount(1);

    // Once cooldown expires, failure notifies again (even if mailer fails).
    $clock->plus(Duration::seconds(600));
    $mail->shouldFail();
    $this->console->call('backup:daily')->assertError();
    expect($http->posted)->toHaveCount(2);
});
