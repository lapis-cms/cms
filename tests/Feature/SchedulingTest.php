<?php

declare(strict_types=1);

use Lapis\Content\PageRepository;
use Lapis\Content\Preview;
use Lapis\Content\ScheduledPublishing;
use Lapis\Database\Db;
use Tempest\Http\Status;

it('publishes a page\'s drafts at the scheduled time', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Old</p>']])->page;
    $this->api()->saveBlock($page->scope(), 'body', '<p>New price</p>', 'richtext');

    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() - 10])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() + 3600])
        ->assertOk();
    expect($this->http->get('/_lapis/api/pending')->body['schedules'])->toHaveKey($page->scope());

    // Not yet.
    $this->asGuest();
    $this->assertSeeText($this->visit('/promo'), 'Old');

    // The time comes: the next page request publishes it, before the page cache.
    $this->container->get(Db::class)->run('UPDATE schedules SET publish_at = ?', [time() - 1]);
    $this->container->get(ScheduledPublishing::class)->schedule('page:999', time() - 1, null); // refreshes the "next" file
    $this->assertSeeText($this->visit('/promo'), 'New price');
    $this->assertPublished('promo', 'body', '<p>New price</p>');
    expect($this->container->get(ScheduledPublishing::class)->all())->toBeEmpty();
});

it('runs due schedules from the console', function () {
    $page = $this->page('promo', 'Promo')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>From the console</p>']])->page;
    $this->container->get(ScheduledPublishing::class)->schedule($page->scope(), time() + 60, null);
    $this->container->get(Db::class)->run('UPDATE schedules SET publish_at = ?', [time() - 1]);

    $this->console->call('publish:scheduled')->assertSuccess()->assertContains('1 draft');
    $this->assertPublished('promo', 'body', '<p>From the console</p>');
});

it('can cancel a schedule', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->page;

    $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => time() + 600]);
    $cancelled = $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => null])->assertOk();

    expect($this->container->get(ScheduledPublishing::class)->all())->toBeEmpty();
    expect($cancelled->body['schedules'])->toBeInstanceOf(stdClass::class);
});

it('rebuilds the next-scheduled-publish cache file if it was deleted', function () {
    $page = $this->page('promo', 'Promo')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Rebuilt</p>']])->page;
    $scheduling = $this->container->get(ScheduledPublishing::class);
    $scheduling->schedule($page->scope(), time() + 60, null);
    $this->container->get(Db::class)->run('UPDATE schedules SET publish_at = ?', [time() - 1]);

    $cacheFile = $this->paths->cache('next-scheduled-publish');
    if (is_file($cacheFile)) {
        unlink($cacheFile);
    }

    expect($scheduling->runIfDue())->toBe(1);
    $this->assertPublished('promo', 'body', '<p>Rebuilt</p>');
});

it('shows a page with its drafts through a preview link, and nothing else', function () {
    $this
        ->page('promo', 'Promo')
        ->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Live price</p>']])
        ->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Upcoming price</p>']]);
    $this->page('titkos', 'Titkos', status: 'draft')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Titkos text</p>']]);
    $this->actingAsEditor();

    $link = $this->api()->post('preview-link', ['path' => 'promo', 'hours' => 2])->assertOk()->body['url'];
    $secret = $this->api()->post('preview-link', ['path' => 'titkos'])->body['url'];
    $this->asGuest();

    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
    $response = $this->visit('/promo', $query)->assertOk();

    $this
        ->assertSeeText($response, 'Upcoming price')
        ->assertDontSeeEditor($response)
        ->assertHeaderContains($response, 'X-Robots-Tag', 'noindex')
        ->assertHeaderContains($response, 'Cache-Control', 'no-store');

    // The same token does not open another page.
    $this->assertSeeText($this->visit('/contact', $query), 'Contact');
    $this->visit('/titkos', $query)->assertNotFound();

    // A hidden page opens with its own token.
    parse_str((string) parse_url($secret, PHP_URL_QUERY), $secretQuery);
    $this->assertSeeText($this->visit('/titkos', $secretQuery)->assertOk(), 'Titkos text');

    // Without or with a forged token: the published page.
    $this->assertSeeText($this->visit('/promo'), 'Live price');
    $this->assertSeeText($this->visit('/promo', ['preview' => "{$query['preview']}x"]), 'Live price');
});

it('rejects expired preview links', function () {
    $preview = $this->container->get(Preview::class);
    $link = $preview->link('promo', 1);
    parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

    expect($preview->activate($query['preview'], 'promo'))->toBeTrue();

    $expired = rtrim(strtr(base64_encode(json_encode(['p' => 'promo', 'e' => time() - 1])), from: '+/', to: '-_'), characters: '=');

    expect($preview->activate($expired . '.' . explode('.', $query['preview'])[1], 'promo'))->toBeFalse();
});

it('unpublishes a page at the scheduled time, and only then', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Sale</p>']])->page;
    $at = time() + 3600;

    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() - 5, 'action' => 'unpublish'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
    expect($this->api()->post('schedule', ['scope' => $page->scope(), 'at' => $at, 'action' => 'unpublish'])->assertOk()->body['page']->unpublishAt)->toBe($at);

    $scheduling = $this->container->get(ScheduledPublishing::class);
    $scheduling->runDue();
    expect($this->container->get(PageRepository::class)->find($page->id)->status)->toBe('published');

    $db = $this->container->get(Db::class);
    $db->run('UPDATE pages SET unpublish_at = ? WHERE id = ?', [time() - 1, $page->id]);
    $scheduling->refresh();
    $this->console->call('publish:scheduled')->assertSuccess();

    $after = $this->container->get(PageRepository::class)->find($page->id);
    expect($after->status)->toBe('draft')->and($after->unpublishAt)->toBeNull();
    expect($db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'page.updated'"))->toBeGreaterThan(0);
    $this->asGuest();
    $this->visit('/promo')->assertNotFound();
});

it('cancels a scheduled unpublish and keeps the page published', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->page;

    $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => time() + 600, 'action' => 'unpublish']);
    $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => null, 'action' => 'unpublish'])->assertOk();

    expect($this->container->get(PageRepository::class)->find($page->id)->unpublishAt)->toBeNull();
});

it('combines a scheduled publish with a scheduled unpublish, and ignores a page already hidden', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Fresh</p>']])->page;
    $hidden = $this->page('old', 'Old', status: 'draft')->page;
    $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => time() + 600]);
    $this->api()->post('schedule', ['scope' => $page->scope(), 'at' => time() + 7200, 'action' => 'unpublish']);
    $this->api()->post('schedule', ['scope' => $hidden->scope(), 'at' => time() + 600, 'action' => 'unpublish']);

    $db = $this->container->get(Db::class);
    $db->run('UPDATE schedules SET publish_at = ?', [time() - 1]);
    $db->run('UPDATE pages SET unpublish_at = ? WHERE id = ?', [time() - 1, $hidden->id]);
    $scheduling = $this->container->get(ScheduledPublishing::class);

    expect($scheduling->runDue())->toBe(1);
    $pages = $this->container->get(PageRepository::class);
    expect($pages->find($page->id)->status)->toBe('published')->and($pages->find($page->id)->unpublishAt)->not->toBeNull();
    expect($pages->find($hidden->id)->unpublishAt)->toBeNull();

    $db->run('UPDATE pages SET unpublish_at = ? WHERE id = ?', [time() - 1, $page->id]);
    $scheduling->runDue();
    expect($pages->find($page->id)->status)->toBe('draft');
});

it('clears a scheduled unpublish when the page is moved to trash', function () {
    $this->actingAsEditor();
    $page = $this->page('promo', 'Promo')->page;

    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() + 3600, 'action' => 'unpublish'])
        ->assertOk();
    $trashed = $this->api()->post('page/delete', ['id' => $page->id])->assertOk()->body['page'];

    expect($trashed->unpublishAt)->toBeNull();
    expect((string) file_get_contents($this->paths->cache('next-scheduled-publish')))->toBeEmpty();

    $restored = $this->container->get(PageRepository::class)->restore($trashed);
    expect($restored->unpublishAt)->toBeNull();
});
