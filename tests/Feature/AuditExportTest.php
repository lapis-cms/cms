<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Database\Db;
use Tempest\Http\Status;

it('exports the audit log as CSV with headers and formula-injection protection', function () {
    $this->actingAsEditor('boss@example.com');
    $log = $this->container->get(AuditLog::class);

    $log->record('page.created', '=HYPERLINK("https://evil.example")', '/about', ['type' => 'page']);
    $log->record('page.updated', '+1+1', '/contact');
    $log->record('page.deleted', '-2+3');
    $log->record('settings.saved', '@SUM(A1:A2)');
    $log->record('media.uploaded', "\tcalc.exe");
    $log->record('media.deleted', "\r=cmd");

    $date = gmdate('Y-m-d');
    $response = $this->http
        ->get('/_lapis/api/log/export', ['format' => 'csv'])
        ->assertOk()
        ->assertHeaderContains('Content-Type', 'text/csv; charset=utf-8')
        ->assertHeaderContains('Content-Disposition', "attachment; filename=\"audit-log-{$date}.csv\"")
        ->assertHeaderContains('Cache-Control', 'private, no-store');

    $csv = (string) $response->body;

    expect($csv)
        ->toStartWith("\xEF\xBB\xBF")
        ->toContain('"Time (UTC)";User;Action;Subject;URL;Details')
        ->toContain("'=HYPERLINK(\"\"https://evil.example\"\")")
        ->toContain("'+1+1")
        ->toContain("'-2+3")
        ->toContain("'@SUM(A1:A2)")
        ->toContain("'\tcalc.exe")
        ->toContain("'\r=cmd");
});

it('exports the audit log as JSON with headers and structured entries', function () {
    $this->actingAsEditor('boss@example.com');
    $log = $this->container->get(AuditLog::class);

    $log->record('page.created', 'About', '/about', ['type' => 'page']);
    $log->record('signed_in', 'boss@example.com');

    $date = gmdate('Y-m-d');
    $response = $this->http
        ->get('/_lapis/api/log/export', ['format' => 'json'])
        ->assertOk()
        ->assertHeaderContains('Content-Type', 'application/json')
        ->assertHeaderContains('Content-Disposition', "attachment; filename=\"audit-log-{$date}.json\"")
        ->assertHeaderContains('Cache-Control', 'private, no-store');

    /** @var list<array<string, mixed>> $items */
    $items = json_decode((string) $response->body, associative: true, flags: JSON_THROW_ON_ERROR);

    expect($items)->toHaveCount(3);
    expect($items[1])
        ->toMatchArray([
            'action' => 'page.created',
            'subject' => 'About',
            'url' => '/about',
            'detail' => ['type' => 'page'],
        ])
        ->and($items[2]['action'])
        ->toBe('signed_in');
});

it('filters exported entries by action, user and date range, and refuses unknown formats', function () {
    $this->actingAsEditor('boss@example.com');
    $editorId = $this->container->get(Auth::class)->createUser('writer@example.com', 'long-secret-2', name: 'Writer', role: Role::Editor);
    $log = $this->container->get(AuditLog::class);
    $db = $this->container->get(Db::class);

    $log->record('page.created', 'Old page', '/old');
    $db->run("UPDATE audit_log SET created_at = '2025-01-10 10:00:00' WHERE subject = ?", ['Old page']);

    $log->record('page.updated', 'Recent page', '/recent', userId: $editorId);
    $db->run("UPDATE audit_log SET created_at = '2026-06-15 12:00:00' WHERE subject = ?", ['Recent page']);

    $log->record('signed_in', 'boss@example.com');
    $db->run("UPDATE audit_log SET created_at = '2026-06-16 09:00:00' WHERE action = 'signed_in'");

    /** @var list<array<string, mixed>> $byAction */
    $byAction = json_decode(
        (string) $this->http->get('/_lapis/api/log/export', ['format' => 'json', 'action' => 'page'])->assertOk()->body,
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
    expect(array_column($byAction, 'subject'))->toBe(['Old page', 'Recent page']);

    /** @var list<array<string, mixed>> $byRange */
    $byRange = json_decode(
        (string) $this->http->get('/_lapis/api/log/export', ['format' => 'json', 'from' => '2026-06-01', 'to' => '2026-06-15'])->assertOk()->body,
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
    expect(array_column($byRange, 'subject'))->toBe(['Recent page']);

    /** @var list<array<string, mixed>> $byUser */
    $byUser = json_decode(
        (string) $this->http->get('/_lapis/api/log/export', ['format' => 'json', 'user' => (string) $editorId])->assertOk()->body,
        associative: true,
        flags: JSON_THROW_ON_ERROR,
    );
    expect(array_column($byUser, 'subject'))->toBe(['Recent page']);

    $this->http->get('/_lapis/api/log/export', ['format' => 'xml'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('forbids editors and anonymous visitors from exporting the audit log', function () {
    $this->http->get('/_lapis/api/log/export', ['format' => 'csv'])->assertStatus(Status::UNAUTHORIZED);
    $this->http->get('/_lapis/api/log/export', ['format' => 'json'])->assertStatus(Status::UNAUTHORIZED);

    $this->actingAsEditor('writer@example.com', Role::Editor);
    $this->http->get('/_lapis/api/log/export', ['format' => 'csv'])->assertStatus(Status::FORBIDDEN);
    $this->http->get('/_lapis/api/log/export', ['format' => 'json'])->assertStatus(Status::FORBIDDEN);
});

it('exports CSV and JSON from the console, to stdout or a file', function () {
    $log = $this->container->get(AuditLog::class);
    $log->record('page.created', '=FORMULA()', '/home', ['type' => 'page']);
    $log->record('settings.saved', 'site_name', null, ['keys' => ['site_name']]);

    $this->console
        ->call('log:export --format=csv')
        ->assertSuccess()
        ->assertContains("'=FORMULA()")
        ->assertContains('settings.saved');

    $csvFile = $this->paths->storage('audit-test.csv');
    $jsonFile = $this->paths->storage('audit-test.json');

    $this->console->call("log:export --format=csv --output={$csvFile}")->assertSuccess();
    $this->console->call("log:export --format=json --action=page --output={$jsonFile}")->assertSuccess();

    expect($csvFile)->toBeFile();
    expect((string) file_get_contents($csvFile))->toStartWith("\xEF\xBB\xBF")->toContain("'=FORMULA()");

    expect($jsonFile)->toBeFile();
    /** @var list<array<string, mixed>> $decoded */
    $decoded = json_decode((string) file_get_contents($jsonFile), associative: true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toHaveCount(1)->and($decoded[0]['action'])->toBe('page.created');

    $this->console->call('log:export --format=yaml')->assertInvalid();
});
