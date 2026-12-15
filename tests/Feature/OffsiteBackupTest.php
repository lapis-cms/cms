<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Lapis\Auth\Auth;
use Lapis\Backup\OffsiteTarget;
use Lapis\Backup\S3Target;
use Lapis\Events\BackupCreated;
use Lapis\LapisConfig;
use Tempest\EventBus\EventBus;

/*
 * Backups copied off the server: the BackupCreated event, the upload after
 * `backup` and `backup:daily` (an S3 bucket behind Guzzle's MockHandler, or a
 * fake target), retention there, a failing upload, `backup:push` and doctor.
 */

/** A target that keeps the files in memory; with $error every call but delete() throws it. */
$memoryTarget = static fn (array $files = [], ?string $error = null): OffsiteTarget => new class($files, $error) implements OffsiteTarget {
    public function __construct(
        public array $files,
        private ?string $error,
    ) {}

    public function name(): string
    {
        return 'memory://backups';
    }

    public function upload(string $file, string $name): void
    {
        null === $this->error || throw new RuntimeException($this->error);
        $this->files[$name] = file_get_contents($file);
    }

    public function list(): array
    {
        null === $this->error || throw new RuntimeException($this->error);

        return array_keys($this->files);
    }

    public function delete(string $name): void
    {
        unset($this->files[$name]);
    }
};

it('dispatches BackupCreated with the archive', function () {
    $seen = null;
    $this->container->get(EventBus::class)->listen(function (BackupCreated $event) use (&$seen): void {
        $seen = $event;
    });

    $this->console->call('backup --name=evented')->assertSuccess();

    expect($seen)
        ->toBeInstanceOf(BackupCreated::class)
        ->and($seen->name)
        ->toBe('evented.tar.gz')
        ->and($seen->path)
        ->toBe($this->paths->storage('backups/evented.tar.gz'))
        ->and($seen->size)
        ->toBe(filesize($seen->path))
        ->and($seen->createdAt)
        ->toBeGreaterThan(0);
});

it('uploads the daily backup to an S3 bucket and keeps backupKeep automatic backups there', function () {
    $history = [];
    $listing = <<<'XML'
    <?xml version="1.0" encoding="UTF-8"?>
    <ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/"><IsTruncated>false</IsTruncated>
      <Contents><Key>site/lapis-20991231-000000.tar.gz</Key></Contents>
      <Contents><Key>site/lapis-20260102-000000.tar.gz</Key></Contents>
      <Contents><Key>site/lapis-20260101-000000.tar.gz</Key></Contents>
      <Contents><Key>site/before-update.tar.gz</Key></Contents>
      <Contents><Key>site/lapis-notes.txt</Key></Contents>
    </ListBucketResult>
    XML;
    $stack = HandlerStack::create(new MockHandler([new Response(200), new Response(200, [], $listing), new Response(204), new Response(204)]));
    $stack->push(Middleware::history($history));
    $config = $this->container->get(LapisConfig::class);
    $config->backupKeep = 1;
    $config->backupOffsite = new S3Target(
        'my-backups',
        'AKIDEXAMPLE',
        'secret',
        endpoint: 'https://account.r2.cloudflarestorage.com',
        region: 'auto',
        prefix: 'site',
        http: new Client(['handler' => $stack]),
    );

    $this->console
        ->call('backup:daily')
        ->assertSuccess()
        ->assertContains('Uploaded to s3://my-backups/site')
        ->assertContains('old offsite backup deleted: lapis-20260102-000000.tar.gz');

    $requests = array_map(static fn (array $entry) => $entry['request'], $history);
    $local = basename(glob($this->paths->storage('backups/lapis-*.tar.gz'))[0]);

    expect(array_map(static fn ($r) => "{$r->getMethod()} {$r->getUri()}", $requests))
        ->toBe([
            "PUT https://account.r2.cloudflarestorage.com/my-backups/site/{$local}",
            'GET https://account.r2.cloudflarestorage.com/my-backups/?delimiter=%2F&list-type=2&prefix=site%2F',
            'DELETE https://account.r2.cloudflarestorage.com/my-backups/site/lapis-20260102-000000.tar.gz',
            'DELETE https://account.r2.cloudflarestorage.com/my-backups/site/lapis-20260101-000000.tar.gz',
        ])
        ->and((string) $requests[0]->getBody())
        ->toBe(file_get_contents($this->paths->storage("backups/{$local}")))
        ->and($requests[0]->getHeaderLine('x-amz-content-sha256'))
        ->toBe(hash_file('sha256', $this->paths->storage("backups/{$local}")))
        ->and($requests[0]->getHeaderLine('Authorization'))
        ->toStartWith('AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/')
        ->toContain('/auto/s3/aws4_request,SignedHeaders=host;x-amz-content-sha256;x-amz-date,Signature=');
});

it('keeps the local backup and fails backup:daily when the upload fails', function () {
    $stack = HandlerStack::create(new MockHandler([new Response(403, [], '<Error><Code>AccessDenied</Code></Error>')]));
    $this->container->get(LapisConfig::class)->backupOffsite = new S3Target('my-backups', 'key', 'secret', http: new Client(['handler' => $stack]));

    $this->console
        ->call('backup:daily')
        ->assertError()
        ->assertContains('Backup done')
        ->assertContains('failed (the local backup is kept)')
        ->assertContains('403 (AccessDenied)');

    expect(glob($this->paths->storage('backups/lapis-*.tar.gz')))->toHaveCount(1);
});

it('makes a backup only on the server with --offsite=false', function () use ($memoryTarget) {
    $target = $memoryTarget();
    $this->container->get(LapisConfig::class)->backupOffsite = $target;

    $this->console->call('backup --name=local-only --offsite=false')->assertSuccess()->assertDoesNotContain('Uploaded');

    expect($target->files)->toBeEmpty();
});

it('pushes an existing backup with backup:push, and refuses without a target', function () use ($memoryTarget) {
    $this->console->call('backup --name=later')->assertSuccess();
    $this->console->call('backup:push later')->assertInvalid()->assertContains('backupOffsite');

    $target = $memoryTarget();
    $this->container->get(LapisConfig::class)->backupOffsite = $target;

    $this->console->call('backup:push later')->assertSuccess()->assertContains('Uploaded to memory://backups');
    $this->console->call('backup:push nincs')->assertInvalid();

    expect($target->files['later.tar.gz'])->toBe(file_get_contents($this->paths->storage('backups/later.tar.gz')));
});

it('reports the offsite target in doctor', function () use ($memoryTarget) {
    $this->container->get(Auth::class)->createUser('doc@example.com', 'long-secret');
    $config = $this->container->get(LapisConfig::class);

    $this->console->call('doctor')->assertSuccess()->assertContains('Offsite backup')->assertContains('not set up');

    $config->backupOffsite = $memoryTarget(['lapis-20260101-000000.tar.gz' => 'x']);
    $this->console->call('doctor')->assertSuccess()->assertContains('memory://backups: 1 files');

    $config->backupOffsite = $memoryTarget(error: 'connection refused');
    $this->console->call('doctor')->assertSuccess()->assertContains('memory://backups unreachable: connection refused');
});
