<?php

declare(strict_types=1);

use Lapis\Audit\AuditLog;
use Lapis\Auth\Role;
use Lapis\Content\BlockRepository;
use Lapis\Content\MediaLibrary;
use Lapis\Content\Page;
use Lapis\Content\PagePathConflict;
use Lapis\Content\PageRepository;
use Lapis\Content\ScheduledPublishing;
use Lapis\Database\Db;
use Lapis\Events\PageDeleted;
use Lapis\Events\PageRestored;
use Lapis\Events\PageTrashed;
use Lapis\LapisConfig;
use Lapis\View\Cms;
use Tempest\Console\Scheduler\SchedulerConfig;
use Tempest\EventBus\EventBus;
use Tempest\Http\Status;

use function Tempest\Container\get;

it('soft-deletes a page, preserves blocks and revisions, and hides it everywhere publicly', function () {
    $this->actingAsEditor();
    $trashedEvents = [];
    $deletedEvents = [];
    get(EventBus::class)->listen(static function (PageTrashed $event) use (&$trashedEvents): void {
        $trashedEvents[] = $event->page->id;
    });
    get(EventBus::class)->listen(static function (PageDeleted $event) use (&$deletedEvents): void {
        $deletedEvents[] = $event->page->id;
    });

    $page = $this
        ->page('blog/launch', 'Launch Post', type: 'post')
        ->with(['meta' => ['in_menu' => true]])
        ->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Published body</p>']])
        ->page;
    $this->api()->saveBlock($page->scope(), 'body', '<p>Draft body</p>', 'richtext')->assertOk();

    // Schedule a future publish for this page to verify trashing cancels it.
    $this
        ->api()
        ->post('schedule', ['scope' => $page->scope(), 'at' => time() + 3600])
        ->assertOk();

    $blocks = new BlockRepository(get(Db::class));
    expect($blocks->pendingCount())->toBe(1);

    // Publicly live before trashing.
    $this->asGuest();
    $this->visit('/blog/launch')->assertOk();
    expect((string) $this->visit('/sitemap.xml')->body)->toContain('/blog/launch</loc>');
    expect(array_column(get(Cms::class)->menu(), 'url'))->toContain('/blog/launch');

    // Trash via existing delete endpoint.
    $this->actingAsEditor();
    $res = $this->api()->post('page/delete', ['id' => $page->id])->assertOk()->body;

    expect($res['ok'])->toBeTrue()->and($res['page']->deletedAt)->not->toBeNull();
    expect($trashedEvents)->toBe([$page->id])->and($deletedEvents)->toBeEmpty();

    // Hidden publicly (404) for both guests and signed-in editors.
    $this->visit('/blog/launch')->assertNotFound();
    $this->asGuest();
    $this->visit('/blog/launch')->assertNotFound();

    // Excluded from sitemap, menu, $cms->pages(), and $cms->find().
    expect((string) $this->visit('/sitemap.xml')->body)->not->toContain('/blog/launch');
    $cms = get(Cms::class);
    expect(array_column($cms->menu(), 'url'))->not->toContain('/blog/launch');
    expect(array_column($cms->pages(), 'path'))->not->toContain('blog/launch');
    expect($cms->find('blog/launch'))->toBeNull();

    // Excluded from active API listing (which reports trashCount), dormant pending drafts, and schedules.
    $this->actingAsEditor();
    $pagesRes = $this->http->get('/_lapis/api/pages')->assertOk()->body;
    expect(array_column($pagesRes['items'], 'path'))->not->toContain('blog/launch')->and($pagesRes['trashCount'])->toBe(1);
    expect($blocks->pendingCount())->toBe(0);
    expect($blocks->pending())->toBeEmpty();
    expect(get(ScheduledPublishing::class)->all())->not->toHaveKey($page->scope());

    // Publishing all or discarding all leaves trashed page drafts untouched.
    $this->api()->publish()->assertOk();
    $this->api()->discard()->assertOk();

    // Blocks and revisions are still stored in the database.
    expect($blocks->value($page->scope(), 'body'))->toBe('<p>Published body</p>');
    expect($blocks->value($page->scope(), 'body', draft: true))->toBe('<p>Draft body</p>');
    expect($blocks->revisions($page->scope(), 'body'))->toHaveCount(1);

    // Audit log records page.trashed with path and actor.
    $log = get(AuditLog::class)->list(action: 'page');
    expect($log['items'][0]['action'])->toBe('page.trashed')->and($log['items'][0]['subject'])->toBe('Launch Post');
});

it('excludes trashed pages from duplicate SEO titles and media usage checks while preserving media rewrites', function () {
    $file = $this->upload('used.jpg', self::image(40, 30));
    $a = $this->page('one', 'Same Title')->with(['meta' => ['image' => $file['url']]])->page;
    $this->page('two', 'Same Title');

    $this->actingAsEditor();
    expect($this->http->get('/_lapis/api/seo')->assertOk()->body['duplicateTitles'])->toHaveCount(1);
    expect(get(MediaLibrary::class)->usages($file['id']))->toHaveCount(1);

    // Trashing removes duplicate title warning and active media usage.
    get(PageRepository::class)->trash($a);

    expect($this->http->get('/_lapis/api/seo')->assertOk()->body['duplicateTitles'])->toBeEmpty();
    expect(get(MediaLibrary::class)->usages($file['id']))->toBeEmpty();

    // Replacing the file still rewrites the trashed page's meta so restore keeps a valid URL.
    $new = get(MediaLibrary::class)->replace($file['id'], self::makeUpload('swap.png', self::image(40, 30, 'png')));
    $restored = get(PageRepository::class)->restore($a);
    expect($restored->meta('image'))->toBe($new['url']);
});

it('lists trashed pages with deletion metadata and supports ?trash=1 and /pages/trash', function () {
    $this->actingAsEditor('alice@example.com');
    $first = $this->page('blog/first', 'First Post', type: 'post')->page;
    $second = $this->page('blog/second', 'Second Post', type: 'post')->page;

    $this->clock('2026-06-01 10:00:00');
    $this->api()->post('page/delete', ['id' => $first->id])->assertOk();

    $this->clock('2026-06-02 15:30:00');
    $this->http->delete("/_lapis/api/pages/{$second->id}", headers: ['X-Lapis-Token' => $this->container->get(Lapis\Auth\Auth::class)->token()])->assertOk();

    $viaQuery = $this->http->get('/_lapis/api/pages', ['trash' => 1])->assertOk()->body['items'];
    $viaEndpoint = $this->http->get('/_lapis/api/pages/trash')->assertOk()->body['items'];

    expect($viaQuery)->toHaveCount(2)->and($viaEndpoint)->toHaveCount(2);
    expect($viaQuery[0]['path'])->toBe('blog/second');
    expect($viaQuery[0]['deleted_at'])->toBe('2026-06-02 15:30:00');
    expect($viaQuery[0]['deleted_by'])->not->toBeNull();
    expect($viaQuery[0]['deletedByName'])->toBe('Test Editor');
    expect($viaQuery[1]['path'])->toBe('blog/first');
    expect($viaQuery[1]['deleted_at'])->toBe('2026-06-01 10:00:00');
});

it('restores a trashed page along with its blocks, drafts and revisions', function () {
    $this->actingAsEditor();
    $restoredEvents = [];
    get(EventBus::class)->listen(static function (PageRestored $event) use (&$restoredEvents): void {
        $restoredEvents[] = $event->page->id;
    });

    $page = $this
        ->page('blog/recover-me', 'Recover Me', type: 'post')
        ->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Live content</p>']])
        ->withDrafts(['body' => ['type' => 'richtext', 'value' => '<p>Pending draft</p>']])
        ->page;

    $this->api()->post('page/delete', ['id' => $page->id])->assertOk();
    $this->asGuest();
    $this->visit('/blog/recover-me')->assertNotFound();

    $this->actingAsEditor();
    $res = $this->api()->post('pages/restore', ['id' => $page->id])->assertOk()->body;

    expect($res['ok'])->toBeTrue()->and($res['page']->deletedAt)->toBeNull()->and($restoredEvents)->toBe([$page->id]);

    // Blocks, drafts, revisions, and public visibility are all back.
    $this->asGuest();
    $this->assertSeeText($this->visit('/blog/recover-me')->assertOk(), 'Live content');
    expect((string) $this->visit('/sitemap.xml')->body)->toContain('/blog/recover-me</loc>');

    $blocks = new BlockRepository(get(Db::class));
    expect($blocks->pendingCount())->toBe(1);
    expect($blocks->value($page->scope(), 'body', draft: true))->toBe('<p>Pending draft</p>');
    expect($blocks->revisions($page->scope(), 'body'))->toHaveCount(1);

    $log = get(AuditLog::class)->list(action: 'page');
    expect($log['items'][0]['action'])->toBe('page.restored')->and($log['items'][0]['url'])->toBe('/blog/recover-me');
});

it('returns 409 conflict when restoring onto a path occupied by a new page', function () {
    $this->actingAsEditor();
    $pages = get(PageRepository::class);

    $original = $pages->create('blog/occupied', 'Original', type: 'post', status: 'published');
    $pages->trash($original);

    // Creating a new page at the same path while the original is in trash succeeds.
    $replacement = $pages->create('blog/occupied', 'Replacement', type: 'post', status: 'published');
    expect($replacement->id)->not->toBe($original->id);

    // Repository throws PagePathConflict.
    expect(static fn (): Page => $pages->restore('blog/occupied'))->toThrow(PagePathConflict::class);

    // API returns 409 Conflict cleanly.
    $this
        ->api()
        ->post('pages/restore', ['id' => $original->id])
        ->assertStatus(Status::CONFLICT)
        ->assertJsonContains(['ok' => false]);

    // Both records remain intact in their respective states.
    expect($pages->findByPath('blog/occupied')?->id)->toBe($replacement->id);
    expect($pages->findTrashed((int) $original->id))->not->toBeNull();

    // Once the occupying page moves away, restoring the original succeeds.
    $pages->update($replacement, ['path' => 'blog/occupied-new']);
    $restored = $this->api()->post('pages/restore', ['id' => $original->id])->assertOk()->body['page'];
    expect($restored->id)->toBe($original->id)->and($pages->findByPath('blog/occupied')?->id)->toBe($original->id);
});

it('supports PageRepository trash, restore, purge by path and cleans translation slots safely', function () {
    $config = get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->linkTranslations = true;

    $pages = get(PageRepository::class);
    $hu = $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'about-grp');
    $en = $pages->create('about', 'About', status: 'published', locale: 'en', translationGroup: 'about-grp');

    $pages->trash('about', locale: 'en');
    expect($pages->translations($hu))->toHaveCount(1)->toHaveKey('hu');

    // Another English page joins the translation group while the old one is in trash.
    $newEn = $pages->create('about-us', 'About Us', status: 'published', locale: 'en', translationGroup: 'about-grp');
    expect($pages->translations($hu))->toHaveKey('en');

    // Restoring the trashed English page unlinks it from the occupied translation slot.
    $restoredEn = $pages->restore('about', locale: 'en');
    expect($restoredEn->translationGroup)->toBeNull();
    expect($pages->translations($hu)['en']->id)->toBe($newEn->id);

    // Trashing and purging by path permanently removes everything.
    $pages->trash('about', locale: 'en');
    $pages->purge('about', locale: 'en');
    expect($pages->findTrashed((int) $en->id))->toBeNull();
    expect($pages->find((int) $en->id))->toBeNull();
});

it('permanently deletes a trashed page with blocks and revisions on purge', function () {
    $this->actingAsEditor();
    $deletedEvents = [];
    get(EventBus::class)->listen(static function (PageDeleted $event) use (&$deletedEvents): void {
        $deletedEvents[] = $event->page->id;
    });

    $page = $this
        ->page('blog/purge-me', 'Purge Me', type: 'post')
        ->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Bye</p>']])
        ->page;
    $scope = $page->scope();

    // Active page cannot be purged directly through /pages/purge.
    $this->api()->post('pages/purge', ['id' => $page->id])->assertStatus(Status::NOT_FOUND);

    // Trash then purge.
    $this->api()->post('page/delete', ['id' => $page->id])->assertOk();
    $this->http
        ->delete(
            '/_lapis/api/pages/purge',
            ['id' => $page->id],
            headers: [
                'Content-Type' => 'application/json',
                'X-Lapis-Token' => $this->container->get(Lapis\Auth\Auth::class)->token(),
            ],
        )
        ->assertOk();

    $db = get(Db::class);
    expect($db->value('SELECT COUNT(*) FROM pages WHERE id = ?', [$page->id]))->toBe(0);
    expect($db->value('SELECT COUNT(*) FROM blocks WHERE scope = ?', [$scope]))->toBe(0);
    expect($db->value('SELECT COUNT(*) FROM revisions WHERE scope = ?', [$scope]))->toBe(0);
    expect($deletedEvents)->toBe([$page->id]);

    $log = get(AuditLog::class)->list(action: 'page');
    expect($log['items'][0]['action'])->toBe('page.deleted')->and($log['items'][0]['subject'])->toBe('Purge Me');
});

it('supports ?permanent=1 on page delete endpoints', function () {
    $this->actingAsEditor();
    $page = $this->page('blog/perm', 'Perm', type: 'post')->withBlocks(['body' => 'X'])->page;

    $this->api()->post('page/delete', ['id' => $page->id])->assertOk();
    $this->http
        ->delete(
            "/_lapis/api/pages/{$page->id}",
            query: ['permanent' => 1],
            headers: [
                'X-Lapis-Token' => $this->container->get(Lapis\Auth\Auth::class)->token(),
            ],
        )
        ->assertOk();

    expect(get(Db::class)->value('SELECT COUNT(*) FROM pages WHERE id = ?', [$page->id]))->toBe(0);
    expect(get(Db::class)->value('SELECT COUNT(*) FROM blocks WHERE scope = ?', [$page->scope()]))->toBe(0);
});

it('lets editors (not only admins) trash, list trash, restore, and purge pages', function () {
    $page = $this->page('blog/editor-trash', 'Editor Trash', type: 'post')->page;
    $this->actingAsEditor('writer@example.com', Role::Editor);

    $this->api()->post('page/delete', ['id' => $page->id])->assertOk();
    expect($this->http->get('/_lapis/api/pages?trash=1')->assertOk()->body['items'])->toHaveCount(1);
    $this->api()->post('pages/restore', ['id' => $page->id])->assertOk();
    $this->api()->post('page/delete', ['id' => $page->id])->assertOk();
    $this->api()->post('pages/purge', ['id' => $page->id])->assertOk();
});

it('prunes expired trashed pages via pages:prune-trash using mocked clock', function () {
    $pages = get(PageRepository::class);
    $deletedEvents = [];
    get(EventBus::class)->listen(static function (PageDeleted $event) use (&$deletedEvents): void {
        $deletedEvents[] = $event->page->id;
    });

    $this->clock('2026-01-01 12:00:00');
    $old = $this->page('blog/old-trash', 'Old Trash', type: 'post')->withBlocks(['body' => 'Old'])->page;
    $pages->trash($old);

    $this->clock('2026-01-20 12:00:00');
    $recent = $this->page('blog/recent-trash', 'Recent Trash', type: 'post')->withBlocks(['body' => 'Recent'])->page;
    $pages->trash($recent);

    // At 2026-02-01 (31 days after old, 12 days after recent): only old is purged.
    $this->clock('2026-02-01 12:00:00');
    $this->console->call('pages:prune-trash --days=30')->assertSuccess()->assertContains('1 trashed pages permanently deleted');

    expect($pages->findTrashed((int) $old->id))->toBeNull();
    expect($pages->findTrashed((int) $recent->id))->not->toBeNull();
    expect($deletedEvents)->toBe([$old->id]);

    $db = get(Db::class);
    expect($db->value('SELECT COUNT(*) FROM blocks WHERE scope = ?', [$old->scope()]))->toBe(0);
    expect($db->value('SELECT COUNT(*) FROM revisions WHERE scope = ?', [$old->scope()]))->toBe(0);
    expect($db->value('SELECT COUNT(*) FROM blocks WHERE scope = ?', [$recent->scope()]))->toBe(1);

    // Invalid negative --days is rejected cleanly.
    $this->console->call('pages:prune-trash --days=-1')->assertInvalid();
});

it('registers pages:prune-trash as a daily scheduled command', function () {
    $commands = array_map(
        static fn ($invocation): string => $invocation->getCommandName(),
        get(SchedulerConfig::class)->scheduledInvocations,
    );

    expect($commands)->toContain('pages:prune-trash');
});
