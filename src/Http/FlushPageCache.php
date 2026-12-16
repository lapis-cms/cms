<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Events\BlocksPublished;
use Lapis\Events\DataChanged;
use Lapis\Events\MediaDeleted;
use Lapis\Events\MediaReplaced;
use Lapis\Events\MediaUpdated;
use Lapis\Events\PageCreated;
use Lapis\Events\PageDeleted;
use Lapis\Events\PageRestored;
use Lapis\Events\PagesReordered;
use Lapis\Events\PageTrashed;
use Lapis\Events\PageUpdated;
use Lapis\Events\SettingsSaved;
use Tempest\EventBus\EventHandler;

use function array_all;
use function str_starts_with;

/**
 * @internal Empties the page cache when something visitors see changes:
 * a new page, a page's properties or the pages' order, global settings or blocks, a
 * replaced or deleted file or a moved focus point. A data table's records
 * and a page's own blocks forget only the pages tagged with them. Whoever
 * makes the change (the editor API, scheduled publishing, a console command,
 * a plugin) need not.
 */
// @mago-expect lint:too-many-methods one small handler per Lapis event that changes public output.
final readonly class FlushPageCache
{
    /** The page cache. */
    public function __construct(
        private PageCache $cache,
    ) {}

    /** Drafts went live: only a page's own blocks forget just that page and the pages listing pages. */
    #[EventHandler]
    public function onPublished(BlocksPublished $event): void
    {
        $pagesOnly = array_all($event->scopes, static fn (string $scope): bool => str_starts_with($scope, 'page:') || str_starts_with($scope, 'path:'));

        if (! $pagesOnly || [] === $event->scopes) {
            $this->cache->flush();

            return;
        }

        $this->cache->invalidateTag('pages', ...$event->scopes);
    }

    /** A new page shows in listings, and a static page's blocks move from its path: scope to its page: scope. */
    #[EventHandler]
    public function onPageCreated(PageCreated $_event): void
    {
        $this->cache->flush();
    }

    /** A page's title, path or meta changed. */
    #[EventHandler]
    public function onPageUpdated(PageUpdated $_event): void
    {
        $this->cache->flush();
    }

    /** A page moved to the trash. */
    #[EventHandler]
    public function onPageTrashed(PageTrashed $_event): void
    {
        $this->cache->flush();
    }

    /** A trashed page was restored. */
    #[EventHandler]
    public function onPageRestored(PageRestored $_event): void
    {
        $this->cache->flush();
    }

    /** A page was deleted. */
    #[EventHandler]
    public function onPageDeleted(PageDeleted $_event): void
    {
        $this->cache->flush();
    }

    /** The menu follows the pages' order. */
    #[EventHandler]
    public function onPagesReordered(PagesReordered $_event): void
    {
        $this->cache->flush();
    }

    /** The global settings changed. */
    #[EventHandler]
    public function onSettingsSaved(SettingsSaved $_event): void
    {
        $this->cache->flush();
    }

    /** A file has new content. */
    #[EventHandler]
    public function onMediaReplaced(MediaReplaced $_event): void
    {
        $this->cache->flush();
    }

    /** A file was deleted. */
    #[EventHandler]
    public function onMediaDeleted(MediaDeleted $_event): void
    {
        $this->cache->flush();
    }

    /** Only a moved focus point shows on pages (it changes how they crop the image). */
    #[EventHandler]
    public function onMediaUpdated(MediaUpdated $event): void
    {
        if (! $event->movedFocus()) {
            return;
        }

        $this->cache->flush();
    }

    /** Only the pages that read the table. */
    #[EventHandler]
    public function onDataChanged(DataChanged $event): void
    {
        $this->cache->invalidateTag("data:{$event->table}");
    }
}
