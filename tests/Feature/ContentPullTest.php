<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Lapis\Audit\AuditLog;
use Lapis\Backup\BackupService;
use Lapis\Backup\PullService;
use Lapis\Database\Db;
use Lapis\Paths;
use Tempest\Http\Status;

$pullKey = 'pull-secret-key-0123456789abcdef';
$generalKey = 'general-api-key-0123456789abcdef';

afterEach(function () {
    putenv('LAPIS_PULL_KEY');
    putenv('LAPIS_PULL_URL');
    putenv('LAPIS_API_KEY');
    putenv('APP_ENV');
});

it('rejects unauthenticated and invalid-key requests to backup download with 401', function () use ($pullKey) {
    putenv("LAPIS_PULL_KEY={$pullKey}");

    // Anonymous caller
    $anon = $this->http->post('/_lapis/api/backup/download')->assertStatus(Status::UNAUTHORIZED);
    $this->assertHeaderContains($anon, 'WWW-Authenticate', 'Bearer');
    $this->assertHeaderContains($anon, 'Cache-Control', 'no-store');

    // Wrong key
    $this->http
        ->post('/_lapis/api/backup/download', headers: ['Authorization' => 'Bearer wrong-key-0123456789abcdef'])
        ->assertStatus(Status::UNAUTHORIZED);

    // Editor session cookie alone is never accepted
    $this->actingAsEditor();
    $this->http->post('/_lapis/api/backup/download')->assertStatus(Status::UNAUTHORIZED);
});

it('rejects a general API key without backup pull permission with 403', function () use ($pullKey, $generalKey) {
    putenv("LAPIS_PULL_KEY={$pullKey}");
    putenv("LAPIS_API_KEY={$generalKey}");

    $this->http
        ->post('/_lapis/api/backup/download', headers: ['Authorization' => "Bearer {$generalKey}"])
        ->assertStatus(Status::FORBIDDEN);
});

it('streams a valid tar.gz with database and uploads and logs backup.pulled', function () use ($pullKey) {
    putenv("LAPIS_PULL_KEY={$pullKey}");

    $this->page('pulled-page', 'Pulled Page')->withBlocks(['body' => 'From production']);
    $file = $this->upload('hero.png');

    $response = $this->http
        ->post('/_lapis/api/backup/download', headers: ['Authorization' => "Bearer {$pullKey}"])
        ->assertOk();

    $this->assertHeaderContains($response, 'Content-Type', 'application/gzip');
    $this->assertHeaderContains($response, 'Content-Disposition', 'attachment');
    $this->assertHeaderContains($response, 'Cache-Control', 'private, no-store');

    $bytes = (string) $response->body;
    expect($bytes)->toStartWith("\x1f\x8b");

    // Inspect archive entries
    $tmp = $this->paths->storage('backups', 'inspect-pull.tar.gz');
    file_put_contents($tmp, $bytes);

    try {
        $archive = new PharData($tmp);
        $prefix = "phar://{$archive->getPath()}/";
        $entries = [];

        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $entries[] = substr($entry->getPathname(), strlen($prefix));
        }

        expect($entries)
            ->toContain("uploads/{$file['path']}")
            ->and(in_array('database.sqlite', $entries, strict: true) || in_array('database.json', $entries, strict: true))
            ->toBeTrue();
    } finally {
        unlink($tmp);
    }

    // No leftover temp archives in storage/backups
    expect(glob($this->paths->storage('backups/.pull-*.tar.gz')))->toBeEmpty();

    // Audit log recorded backup.pulled
    $audit = $this->container->get(AuditLog::class)->list(action: 'backup.pulled');
    expect($audit['total'])->toBe(1);
    expect($audit['items'][0]['action'])->toBe('backup.pulled');
});

it('omits uploads when uploads=false is requested on backup download', function () use ($pullKey) {
    putenv("LAPIS_PULL_KEY={$pullKey}");

    $this->page('db-only-page', 'DB Only')->withBlocks(['body' => 'Just DB']);
    $this->upload('skip-me.png');

    // JSON body { uploads: false }
    $response = $this->http
        ->post(
            '/_lapis/api/backup/download',
            body: ['uploads' => false],
            headers: [
                'Authorization' => "Bearer {$pullKey}",
                'Content-Type' => 'application/json',
            ],
        )
        ->assertOk();

    $tmp = $this->paths->storage('backups', 'inspect-db-only.tar.gz');
    file_put_contents($tmp, (string) $response->body);

    try {
        $archive = new PharData($tmp);
        $prefix = "phar://{$archive->getPath()}/";
        $entries = [];

        foreach (new RecursiveIteratorIterator($archive) as $entry) {
            $entries[] = substr($entry->getPathname(), strlen($prefix));
        }

        expect(in_array('database.sqlite', $entries, strict: true) || in_array('database.json', $entries, strict: true))->toBeTrue();
        expect(array_filter($entries, static fn (string $name): bool => str_starts_with($name, 'uploads/')))->toBeEmpty();
    } finally {
        unlink($tmp);
    }
});

it('pulls remote archive via CLI, creates pre-pull safety backup, restores DB and uploads, and cleans up temp file', function () use ($pullKey) {
    putenv("LAPIS_PULL_KEY={$pullKey}");

    // 1. Build a realistic remote backup archive using the endpoint itself
    $this->page('remote-story', 'Remote Story')->withBlocks(['body' => 'Live from prod']);
    $file = $this->upload('prod-photo.png');
    $storedUpload = $this->paths->uploads(substr($file['url'], strlen('/uploads/')));

    $remoteArchiveBytes = (string) $this->http
        ->post('/_lapis/api/backup/download', headers: ['Authorization' => "Bearer {$pullKey}"])
        ->assertOk()
        ->body;

    // 2. Diverge local state (overwrite page, add local-only page, remove upload)
    $this->page('remote-story')->withBlocks(['body' => 'Stale local version']);
    $this->page('local-only', 'Local Only');
    unlink($storedUpload);

    // 3. Inject mocked HTTP client into PullService in the container
    $history = [];
    $stack = HandlerStack::create(new MockHandler([
        new PsrResponse(200, ['Content-Type' => 'application/gzip'], $remoteArchiveBytes),
    ]));
    $stack->push(Middleware::history($history));
    $client = new Client(['handler' => $stack]);

    $this->container->singleton(
        PullService::class,
        new PullService($this->container->get(BackupService::class), $this->container->get(Paths::class), $client),
    );

    // 4. Run `./lapis pull`
    $this->console
        ->call("pull https://prod.example.com --key={$pullKey} --force")
        ->assertSuccess()
        ->assertContains('local safety backup:')
        ->assertContains('1 uploaded files restored')
        ->assertContains('Pulled from https://prod.example.com');

    // 5. Verify outgoing HTTP request
    expect($history)->toHaveCount(1);
    $sentRequest = $history[0]['request'];
    expect((string) $sentRequest->getUri())
        ->toBe('https://prod.example.com/_lapis/api/backup/download')
        ->and($sentRequest->getMethod())
        ->toBe('POST')
        ->and($sentRequest->getHeaderLine('Authorization'))
        ->toBe("Bearer {$pullKey}");

    // 6. Verify restored DB and uploads
    $this->assertPublished('remote-story', 'body', 'Live from prod');
    expect($this->container->get(Db::class)->value("SELECT COUNT(*) FROM pages WHERE path = 'local-only'"))->toBe(0);
    expect($storedUpload)->toBeFile();

    // 7. Verify local pre-pull safety backup was created and temp file cleaned up
    expect(glob($this->paths->storage('backups/pre-pull-*.tar.gz')))->toHaveCount(1);
    expect(glob($this->paths->storage('backups/.pull-*.tar.gz')))->toBeEmpty();
});

it('resolves url and key from env and supports --no-backup', function () use ($pullKey) {
    putenv('LAPIS_PULL_URL=https://staging.example.com/');
    putenv("LAPIS_PULL_KEY={$pullKey}");

    $this->page('env-pulled', 'Env Pulled')->withBlocks(['body' => 'From staging']);
    $remoteBytes = (string) $this->http
        ->post('/_lapis/api/backup/download', headers: ['Authorization' => "Bearer {$pullKey}"])
        ->assertOk()
        ->body;

    $this->page('env-pulled')->withBlocks(['body' => 'Local edit']);

    $stack = HandlerStack::create(new MockHandler([
        new PsrResponse(200, ['Content-Type' => 'application/gzip'], $remoteBytes),
    ]));
    $this->container->singleton(
        PullService::class,
        new PullService($this->container->get(BackupService::class), $this->container->get(Paths::class), new Client(['handler' => $stack])),
    );

    $this->console
        ->call('pull --force --no-backup')
        ->assertSuccess()
        ->assertContains('Pulled from https://staging.example.com');

    $this->assertPublished('env-pulled', 'body', 'From staging');
    expect(glob($this->paths->storage('backups/pre-pull-*.tar.gz')))->toBeEmpty();
});

it('refuses invalid url or missing key cleanly', function () use ($pullKey) {
    // Missing URL
    $this->console
        ->call('pull --force')
        ->assertInvalid()
        ->assertContains('Missing remote URL');

    // Invalid URL scheme
    $this->console
        ->call("pull ftp://example.com --key={$pullKey} --force")
        ->assertInvalid()
        ->assertContains('Invalid remote URL');

    // Missing key
    $this->console
        ->call('pull https://example.com --force')
        ->assertInvalid()
        ->assertContains('Missing pull API key');
});

it('refuses to pull in production unless --force is passed', function () use ($pullKey) {
    putenv('APP_ENV=production');
    putenv('LAPIS_PULL_URL=https://prod.example.com');
    putenv("LAPIS_PULL_KEY={$pullKey}");

    $this->console
        ->call('pull')
        ->assertInvalid()
        ->assertContains('Refusing to pull in production');
});

it('refuses non-gzip responses from the remote server and leaves no temp file behind', function () use ($pullKey) {
    $stack = HandlerStack::create(new MockHandler([
        new PsrResponse(200, ['Content-Type' => 'text/html'], '<html>not a backup</html>'),
    ]));
    $service = new PullService($this->container->get(BackupService::class), $this->container->get(Paths::class), new Client(['handler' => $stack]));

    expect(fn () => $service->pull('https://prod.example.com', $pullKey))
        ->toThrow(RuntimeException::class, 'not return a valid .tar.gz');

    expect(glob($this->paths->storage('backups/.pull-*.tar.gz')))->toBeEmpty();
    expect(glob($this->paths->storage('backups/pre-pull-*.tar.gz')))->toBeEmpty();
});
