<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Role;
use Lapis\Forms\GdprService;
use Lapis\Forms\Submissions;
use Tempest\Http\Status;

it('finds matching submissions across multiple forms case-insensitively and ignores non-matching addresses', function () {
    $submissions = $this->container->get(Submissions::class);
    $gdpr = $this->container->get(GdprService::class);

    $id1 = $submissions->store('contact', ['name' => 'Alice', 'email' => 'Alice@Example.com', 'message' => 'Hello']);
    $id2 = $submissions->store('newsletter', ['subscriber' => '  ALICE@example.com ', 'consent' => true]);
    $submissions->store('contact', ['name' => 'Bob', 'email' => 'bob@example.com', 'message' => 'Other']);
    $submissions->store('contact', ['name' => 'Prefix', 'email' => 'alice@example.com.evil.org', 'message' => 'Not exact']);

    $matches = $gdpr->findByEmail('alice@example.com');

    expect($matches)->toHaveCount(2);
    expect(array_column($matches, 'id'))->toEqualCanonicalizing([$id1, $id2]);
    expect(array_column($matches, 'form'))->toEqualCanonicalizing(['contact', 'newsletter']);
    expect($matches[0])->toHaveKeys(['id', 'form', 'created_at', 'ip', 'data']);

    expect(fn () => $gdpr->findByEmail('not-an-email'))->toThrow(InvalidArgumentException::class);

    $this->actingAsEditor('admin@example.com');
    $response = $this->http->get('/_lapis/api/gdpr', ['email' => 'ALICE@EXAMPLE.COM'])->assertOk()->body;

    expect($response['email'])->toBe('alice@example.com');
    expect($response['count'])->toBe(2);
    expect(array_column($response['items'], 'id'))->toEqualCanonicalizing([$id1, $id2]);

    $this->http->get('/_lapis/api/gdpr', ['email' => 'bad'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('exports matching submissions as structured JSON and formula-safe CSV', function () {
    $submissions = $this->container->get(Submissions::class);

    $submissions->store('contact', [
        'name' => '=HYPERLINK("https://evil.example")',
        'email' => 'alice@example.com',
        'note' => '+1+1',
    ]);
    $submissions->store('support', [
        'email' => 'ALICE@example.com',
        'subject' => '@SUM(A1:A2)',
        'extra' => '-2+3',
        'urgent' => true,
    ]);
    $submissions->store('contact', [
        'name' => 'Bob',
        'email' => 'bob@example.com',
    ]);

    $this->actingAsEditor('admin@example.com');
    $hash = GdprService::emailHash('alice@example.com');

    $jsonResponse = $this->http
        ->get('/_lapis/api/gdpr/export', ['email' => 'alice@example.com', 'format' => 'json'])
        ->assertOk()
        ->assertHeaderContains('Content-Type', 'application/json')
        ->assertHeaderContains('Content-Disposition', "attachment; filename=\"gdpr-{$hash}.json\"")
        ->assertHeaderContains('Cache-Control', 'private, no-store');

    /** @var array{email: string, exported_at: string, count: int, submissions: list<array<string, mixed>>} $decoded */
    $decoded = json_decode((string) $jsonResponse->body, associative: true, flags: JSON_THROW_ON_ERROR);

    expect($decoded['email'])->toBe('alice@example.com');
    expect($decoded['exported_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/');
    expect($decoded['count'])->toBe(2);
    expect($decoded['submissions'])->toHaveCount(2);

    $csvResponse = $this->http
        ->get('/_lapis/api/gdpr/export', ['email' => 'alice@example.com', 'format' => 'csv'])
        ->assertOk()
        ->assertHeaderContains('Content-Type', 'text/csv; charset=utf-8')
        ->assertHeaderContains('Content-Disposition', "attachment; filename=\"gdpr-{$hash}.csv\"")
        ->assertHeaderContains('Cache-Control', 'private, no-store');

    $csv = (string) $csvResponse->body;

    expect($csv)
        ->toStartWith("\xEF\xBB\xBF")
        ->toContain('ID;Form;"Submitted (UTC)"')
        ->toContain("'=HYPERLINK(\"\"https://evil.example\"\")")
        ->toContain("'+1+1")
        ->toContain("'@SUM(A1:A2)")
        ->toContain("'-2+3")
        ->not->toContain('bob@example.com');

    $this->http->get('/_lapis/api/gdpr/export', ['email' => 'alice@example.com', 'format' => 'xml'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('erases all matching submissions across forms and writes a single audit log entry', function () {
    $submissions = $this->container->get(Submissions::class);
    $submissions->store('contact', ['name' => 'Alice 1', 'email' => 'alice@example.com']);
    $submissions->store('contact', ['name' => 'Alice 2', 'email' => 'ALICE@Example.com']);
    $submissions->store('newsletter', ['email' => 'alice@example.com']);
    $submissions->store('contact', ['name' => 'Bob', 'email' => 'bob@example.com']);

    $this->actingAsEditor('admin@example.com');

    $erased = $this->api()->post('gdpr/erase', ['email' => 'Alice@Example.com'])->assertOk()->body;

    expect($erased)
        ->toMatchArray([
            'ok' => true,
            'deleted' => 3,
            'forms' => ['contact' => 2, 'newsletter' => 1],
        ]);

    expect($submissions->list('contact'))->toHaveCount(1);
    expect($submissions->list('contact')[0]['data']['email'])->toBe('bob@example.com');
    expect($submissions->list('newsletter'))->toBeEmpty();

    $log = $this->container->get(AuditLog::class)->list(action: 'gdpr');
    expect($log['total'])->toBe(1);
    expect($log['items'][0]['action'])->toBe('gdpr.erased');
    expect($log['items'][0]['subject'])->toBe('a***@example.com');
    expect($log['items'][0]['detail'])
        ->toMatchArray([
            'deleted' => 3,
            'forms' => ['contact' => 2, 'newsletter' => 1],
            'email_hash' => hash('sha256', data: 'alice@example.com'),
        ]);
});

it('restricts GDPR endpoints to admins and requires a CSRF token for erasure', function () {
    // Guest: 401
    $this->http->get('/_lapis/api/gdpr', ['email' => 'alice@example.com'])->assertStatus(Status::UNAUTHORIZED);
    $this->http->get('/_lapis/api/gdpr/export', ['email' => 'alice@example.com'])->assertStatus(Status::UNAUTHORIZED);
    $this->http->post('/_lapis/api/gdpr/erase', ['email' => 'alice@example.com'])->assertStatus(Status::UNAUTHORIZED);

    // Editor: 403
    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->http->get('/_lapis/api/gdpr', ['email' => 'alice@example.com'])->assertStatus(Status::FORBIDDEN);
    $this->http->get('/_lapis/api/gdpr/export', ['email' => 'alice@example.com', 'format' => 'json'])->assertStatus(Status::FORBIDDEN);
    $this->api()->post('gdpr/erase', ['email' => 'alice@example.com'])->assertStatus(Status::FORBIDDEN);

    // Admin without CSRF token: 403 on write
    $this->actingAsEditor('admin@example.com');
    $this->http->post('/_lapis/api/gdpr/erase', ['email' => 'alice@example.com'])->assertStatus(Status::FORBIDDEN);
});

it('supports gdpr:find, gdpr:export and gdpr:delete --force from the console', function () {
    $submissions = $this->container->get(Submissions::class);
    $id1 = $submissions->store('contact', ['name' => '=CMD()', 'email' => 'cli@example.com']);
    $id2 = $submissions->store('newsletter', ['email' => 'CLI@example.com']);
    $submissions->store('contact', ['name' => 'Keep', 'email' => 'keep@example.com']);

    $this->console
        ->call('gdpr:find cli@example.com')
        ->assertSuccess()
        ->assertContains("#{$id1}")
        ->assertContains("#{$id2}")
        ->assertContains('contact')
        ->assertContains('newsletter');

    $this->console->call('gdpr:find not-an-email')->assertInvalid();

    $jsonFile = $this->paths->storage('gdpr-cli.json');
    $csvFile = $this->paths->storage('gdpr-cli.csv');

    $this->console->call("gdpr:export cli@example.com --format=json --output={$jsonFile}")->assertSuccess();
    $this->console->call("gdpr:export cli@example.com --format=csv --output={$csvFile}")->assertSuccess();
    $this->console->call('gdpr:export cli@example.com --format=csv')->assertSuccess()->assertContains("'=CMD()");
    $this->console->call('gdpr:export cli@example.com --format=xml')->assertInvalid();

    expect($jsonFile)->toBeFile();
    /** @var array{count: int, email: string} $json */
    $json = json_decode((string) file_get_contents($jsonFile), associative: true, flags: JSON_THROW_ON_ERROR);
    expect($json['count'])->toBe(2)->and($json['email'])->toBe('cli@example.com');

    expect($csvFile)->toBeFile();
    expect((string) file_get_contents($csvFile))->toStartWith("\xEF\xBB\xBF")->toContain("'=CMD()");

    $this->console
        ->call('gdpr:delete cli@example.com --force')
        ->assertSuccess()
        ->assertContains('Erased 2 submission(s).');

    expect($this->container->get(GdprService::class)->findByEmail('cli@example.com'))->toBeEmpty();
    expect($submissions->list('contact'))->toHaveCount(1);

    $log = $this->container->get(AuditLog::class)->list(action: 'gdpr');
    expect($log['total'])->toBe(1);
    expect($log['items'][0]['action'])->toBe('gdpr.erased');
    expect($log['items'][0]['user'])->toBe('console');
});
