<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Lapis\Content\PageRepository;
use Lapis\Events\BlocksPublished;
use Lapis\Events\PageUpdated;
use Tempest\EventBus\EventHandler;

use function array_column;
use function array_unique;
use function array_values;
use function in_array;
use function str_starts_with;
use function substr;

/** Queues the URLs of changed public pages for IndexNow. */
final readonly class PingSearchEngines
{
    /** The ping, the pages, and the sitemap (only listed pages are pinged). */
    public function __construct(
        private IndexNow $indexNow,
        private PageRepository $pages,
        private Sitemap $sitemap,
    ) {}

    /** Pings the published pages, or every page for a global block. */
    #[EventHandler]
    public function published(BlocksPublished $event): void
    {
        $enabled = $this->indexNow->enabled();

        if (! $enabled) {
            return;
        }

        $public = array_column($this->sitemap->entries(), 'path');

        // Global blocks (footer, menu…) change every page.
        if (in_array('global', $event->scopes, strict: true)) {
            $this->indexNow->queue($public);

            return;
        }

        $paths = [];

        foreach ($event->scopes as $scope) {
            $page = str_starts_with($scope, 'page:') ? $this->pages->find((int) substr($scope, offset: 5)) : null;

            if (null !== $page && in_array($page->path, $public, strict: true)) {
                $paths[] = $page->path;
            }
        }

        $this->indexNow->queue($paths);
    }

    /** Pings a published public page whose properties changed, at its new (and old, if renamed) path. */
    #[EventHandler]
    public function updated(PageUpdated $event): void
    {
        $ping = $this->indexNow->enabled() && $event->page->isPublished();

        if (! $ping) {
            return;
        }

        // Only ping pages listed in the sitemap (excludes noindex, sitemap_exclude and auth-protected pages).
        $public = array_column($this->sitemap->entries(), 'path');

        if (! in_array($event->page->path, $public, strict: true)) {
            return;
        }

        $this->indexNow->queue(array_values(array_unique([$event->page->path, $event->before->path])));
    }
}
