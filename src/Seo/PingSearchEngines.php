<?php

declare(strict_types=1);

namespace Lapis\Seo;

use InvalidArgumentException;
use Lapis\Content\BlockRepository;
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
use function trim;

/** Queues the URLs of changed public pages for IndexNow. */
final readonly class PingSearchEngines
{
    /** The ping, the pages, and the sitemap (only listed pages are pinged). */
    public function __construct(
        private IndexNow $indexNow,
        private PageRepository $pages,
        private Sitemap $sitemap,
    ) {}

    /**
     * Pings the published pages, or every page for a global block.
     *
     * @throws InvalidArgumentException never: iterates configured locales
     */
    #[EventHandler]
    public function published(BlocksPublished $event): void
    {
        $enabled = $this->indexNow->enabled();

        if (! $enabled) {
            return;
        }

        $public = array_column($this->sitemap->entries(), 'path');

        // Global blocks (footer, menu…) change every page.
        if ($this->hasGlobalScope($event->scopes)) {
            $this->indexNow->queue($public);

            return;
        }

        $paths = [];

        foreach ($event->scopes as $scope) {
            $page = str_starts_with($scope, 'page:') ? $this->pages->find((int) substr($scope, offset: 5)) : null;

            $full = null === $page ? null : trim($page->url(), characters: '/');

            if (null !== $full && in_array($full, $public, strict: true)) {
                $paths[] = $full;
            }
        }

        $this->indexNow->queue($paths);
    }

    /**
     * Pings a published public page whose properties changed, at its new (and old, if renamed) path.
     *
     * @throws InvalidArgumentException never: iterates configured locales
     */
    #[EventHandler]
    public function updated(PageUpdated $event): void
    {
        $ping = $this->indexNow->enabled() && $event->page->isPublished();

        if (! $ping) {
            return;
        }

        // Only ping pages listed in the sitemap (excludes noindex, sitemap_exclude and auth-protected pages).
        $public = array_column($this->sitemap->entries(), 'path');

        $newFull = trim($event->page->url(), characters: '/');
        $oldFull = trim($event->before->url(), characters: '/');

        if (! in_array($newFull, $public, strict: true)) {
            return;
        }

        $this->indexNow->queue(array_values(array_unique([$newFull, $oldFull])));
    }

    /**
     * Whether a scope is global: 'global' or 'global:{locale}'.
     *
     * @param list<string> $scopes
     *
     * @pure
     */
    private function hasGlobalScope(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if (BlockRepository::GLOBAL === $scope || str_starts_with($scope, 'global:')) {
                return true;
            }
        }

        return false;
    }
}
