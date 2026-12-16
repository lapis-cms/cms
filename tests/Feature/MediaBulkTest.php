<?php

declare(strict_types=1);

use Lapis\Database\Db;
use Tempest\Http\Status;

/*
 * The media library's Unused filter and bulk delete: usage counts come from one
 * pass over the content, and files in use stay unless the editor forces it.
 */

// Two unused files and one in use, an editor signed in.
beforeEach(function () {
    $this->a = $this->upload('a.jpg', self::image(40, 30));
    $this->b = $this->upload('b.jpg', self::image(40, 30));
    $this->used = $this->upload('used.jpg', self::image(40, 30));
    $this->useImage('images', 'portrait', $this->used, 'Portrait');
    $this->actingAsEditor();
});

it('lists every file with its usage count and the number of unused ones', function () {
    $used = $this->used;

    $body = $this->http->get('/_lapis/api/media')->assertOk()->body;
    $byId = array_column($body['items'], null, 'id');

    expect($body['unused_count'])
        ->toBe(2)
        ->and($byId[$used['id']])
        ->toMatchArray(['usage_count' => 1, 'used' => true])
        ->and(array_sum(array_column($body['items'], 'usage_count')))
        ->toBe(1);
});

it('lists only the unused files with ?unused=1 and keeps counting all of them', function () {
    [$a, $b] = [$this->a, $this->b];

    $body = $this->http->get('/_lapis/api/media', ['unused' => 1])->assertOk()->body;

    expect(array_column($body['items'], 'id'))
        ->toEqualCanonicalizing([$a['id'], $b['id']])
        ->and($body['unused_count'])
        ->toBe(2)
        ->and(array_unique(array_column($body['items'], 'used')))
        ->toBe([false]);
    expect(array_column($this->http->get('/_lapis/api/media', ['filter' => 'unused', 'q' => 'a.jpg'])->body['items'], 'id'))->toBe([$a['id']]);
});

it('counts a file used only in a trashed page as unused', function () {
    $file = $this->upload('gone.jpg', self::image(40, 30));
    $this->page('old', 'Old')->withBlocks(['hero' => ['type' => 'image', 'value' => ['src' => $file['url'], 'alt' => '']]]);
    expect($this->http->get('/_lapis/api/media')->body['unused_count'])->toBe(2);

    $page = $this->container->get(Db::class)->first("SELECT id FROM pages WHERE path = 'old'");
    $this->api()->post('page/delete', ['id' => $page['id']])->assertOk();

    expect($this->http->get('/_lapis/api/media')->body['unused_count'])->toBe(3);
});

it('deletes several unused files and records each in the audit log', function () {
    [$a, $b] = [$this->a, $this->b];

    $body = $this
        ->api()
        ->post('media/bulk-delete', ['paths' => [$a['path'], $b['path']]])
        ->assertOk()
        ->body;

    expect($body['deleted'])
        ->toBe([$a['path'], $b['path']])
        ->and($body['skipped'])
        ->toBeEmpty()
        ->and($body['deleted_count'])
        ->toBe(2)
        ->and($this->paths->uploads($a['path']))
        ->not->toBeFile()->and($this->paths->uploads($b['path']))
        ->not->toBeFile();

    $log = $this->container->get(Db::class)->all("SELECT subject FROM audit_log WHERE action = 'media.deleted' ORDER BY id");
    expect(array_column($log, 'subject'))->toBe(['a.jpg', 'b.jpg']);
});

it('keeps files in use unless forced, and says where they are used', function () {
    [$a, $used] = [$this->a, $this->used];

    $body = $this
        ->api()
        ->post('media/bulk-delete', ['paths' => [$a['path'], $used['path']]])
        ->assertOk()
        ->body;

    expect($body['deleted'])
        ->toBe([$a['path']])
        ->and($body['skipped'])
        ->toHaveCount(1)
        ->and($body['skipped'][0])
        ->toMatchArray(['path' => $used['path'], 'reason' => 'in_use'])
        ->and(array_column($body['skipped'][0]['usages'], 'url'))
        ->toContain('/images')
        ->and($this->paths->uploads($used['path']))
        ->toBeFile();
});

it('deletes files in use too with force, and prunes their variants', function () {
    $used = $this->used;
    $this->visit('/images'); // makes variants
    expect(Lapis\Media\Variants::filesOf($this->paths, $used['path']))->not->toBeEmpty();

    $body = $this
        ->api()
        ->post('media/bulk-delete', ['paths' => [$used['path']], 'force' => true])
        ->assertOk()
        ->body;

    expect($body['deleted'])
        ->toBe([$used['path']])
        ->and($this->paths->uploads($used['path']))
        ->not
        ->toBeFile()
        ->and(Lapis\Media\Variants::filesOf($this->paths, $used['path']))
        ->toBeEmpty();
});

it('reports paths that are not in the library and deletes nothing outside it', function () {
    $a = $this->a;
    file_put_contents($this->paths->uploads('stray.txt'), data: 'keep me');

    $body = $this
        ->api()
        ->post('media/bulk-delete', ['paths' => ['stray.txt', $a['path'], $a['path']]])
        ->assertOk()
        ->body;

    expect($body['deleted'])
        ->toBe([$a['path']])
        ->and($body['skipped'])
        ->toBe([['path' => 'stray.txt', 'reason' => 'not_found', 'usages' => []]])
        ->and($this->paths->uploads('stray.txt'))
        ->toBeFile();
});

it('refuses path traversal and an empty selection before deleting anything', function () {
    $a = $this->a;

    foreach (['../../.env', '/etc/passwd', '2026/../../x.jpg', "a\0.jpg"] as $path) {
        $this
            ->api()
            ->post('media/bulk-delete', ['paths' => [$a['path'], $path]])
            ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    }

    $this->api()->post('media/bulk-delete', ['paths' => []])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->paths->uploads($a['path']))->toBeFile();
});

it('needs a signed-in editor, the token and a same-site request', function () {
    $file = $this->a;
    $this->asGuest();

    $this->http->post('/_lapis/api/media/bulk-delete', ['paths' => [$file['path']]])->assertStatus(Status::UNAUTHORIZED);

    $this->actingAsEditor();
    $this
        ->api()
        ->post('media/bulk-delete', ['paths' => [$file['path']]], withToken: false)
        ->assertStatus(Status::FORBIDDEN);
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    $this->http
        ->post('/_lapis/api/media/bulk-delete', ['paths' => [$file['path']]], headers: ['Sec-Fetch-Site' => 'cross-site', 'X-Lapis-Token' => 'x'])
        ->assertStatus(Status::FORBIDDEN);
    expect($this->paths->uploads($file['path']))->toBeFile();
});
