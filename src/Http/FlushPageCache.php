<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Events\BlocksPublished;
use Lapis\Events\DataChanged;
use Lapis\Events\MediaDeleted;
use Lapis\Events\MediaReplaced;
use Lapis\Events\MediaUpdated;
use Lapis\Events\PageDeleted;
use Lapis\Events\PageRestored;
use Lapis\Events\PagesReordered;
use Lapis\Events\PageTrashed;
use Lapis\Events\PageUpdated;
use Lapis\Events\SettingsSaved;
use Tempest\EventBus\EventHandler;

/**
 * @internal Empties the page cache when something visitors see changes:
 * published blocks, a page's properties or the pages' order, global
 * settings, a replaced or deleted file or a moved focus point, any data
 * table's records. Whoever makes the change (the
 * editor API, scheduled publishing, a console command, a plugin) need not.
 */
// @mago-expect lint:too-many-methods one small handler per Lapis event that changes public output.
final readonly class FlushPageCache
{
    /** The page cache. */
    public function __construct(
        private PageCache $cache,
    ) {}

    /** Drafts went live. */
    #[EventHandler]
    public function onPublished(BlocksPublished $_event): void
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

    /** Pages may show any table's records. */
    #[EventHandler]
    public function onDataChanged(DataChanged $_event): void
    {
        $this->cache->flush();
    }
}
