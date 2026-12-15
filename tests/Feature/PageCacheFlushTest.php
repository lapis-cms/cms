<?php

declare(strict_types=1);

use Lapis\Content\MediaLibrary;
use Lapis\Content\PageRepository;
use Lapis\Content\ScheduledPublishing;
use Lapis\Settings\Settings;

use function Tempest\Container\get;

/*
 * Whatever changes what visitors see empties the page cache (FlushPageCache,
 * on Lapis's events), whoever makes the change: the editor API, scheduled
 * publishing, code.
 */

it('empties the page cache when visitors would see a change', function (Closure $change) {
    $this->asGuest();
    $this->visit('/contact')->assertOk();
    $this->assertCached('contact');

    $change->call($this);

    $this->assertNotCached('contact');
})->with([
    'blocks published' => [function () {
        $this->actingAsEditor();
        $this->api()->saveBlock('global', 'footer_note', 'New footer');
        $this->api()->publish()->assertOk();
    }],
    'scheduled publishing' => [function () {
        $this->actingAsEditor();
        $this->api()->saveBlock('global', 'footer_note', 'Later');
        get(ScheduledPublishing::class)->schedule('global', time() - 1, null);
        get(ScheduledPublishing::class)->runIfDue();
    }],
    'a page changed' => [function () {
        $pages = get(PageRepository::class);
        $pages->update($pages->ensure('contact'), ['title' => 'Write to us']);
    }],
    'settings saved' => [function () {
        get(Settings::class)->save(['site_name' => 'Morzsa']);
    }],
    'a file replaced' => [function () {
        $file = $this->upload('swap.jpg', self::image(40, 30));
        get(MediaLibrary::class)->replace($file['id'], self::makeUpload('swap.png', self::image(40, 30, 'png')));
    }],
    'a file deleted' => [function () {
        $file = $this->upload('gone.jpg', self::image(40, 30));
        get(MediaLibrary::class)->delete($file['id']);
    }],
    'a focus point moved' => [function () {
        $file = $this->upload('focus.jpg', self::image(40, 30));
        get(MediaLibrary::class)->update($file['id'], ['focus_x' => 0.2]);
    }],
    'pages reordered' => [function () {
        $pages = get(PageRepository::class);
        $pages->reorder([$pages->ensure('contact')->id, $pages->ensure('images')->id]);
    }],
    'a page trashed' => [function () {
        $pages = get(PageRepository::class);
        $pages->trash($pages->ensure('contact'));
    }],
    'a page restored' => [function () {
        $pages = get(PageRepository::class);
        $page = $pages->ensure('contact');
        $pages->trash($page);
        $this->asGuest();
        $this->visit('/contact')->assertOk();
        $this->assertCached('contact');
        $pages->restore($page);
    }],
]);

it('keeps the page cache when only a file\'s alt text changes', function () {
    $file = $this->upload('alt.jpg', self::image(40, 30));
    $this->asGuest();
    $this->visit('/contact')->assertOk();

    get(MediaLibrary::class)->update($file['id'], ['alt' => 'A bakery']);

    $this->assertCached('contact');
});

it('keeps the pages in a Tempest cache of their own', function () {
    $loaders = get(Lapis\Routing\LoaderCache::class);
    $rule = new Lapis\Routing\Cached(ttl: 60);
    $loaders->put('kept', $rule, ['loaded' => true]);
    $this->asGuest();
    $this->visit('/contact')->assertOk();
    $this->assertCached('contact');
    expect(glob($this->paths->cache('pages/*')))->not->toBeEmpty();

    get(Lapis\Http\PageCache::class)->flush();

    $this->assertNotCached('contact');
    expect($loaders->get('kept', $rule))->toBe(['loaded' => true]);
});
