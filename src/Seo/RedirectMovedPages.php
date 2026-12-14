<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Lapis\Events\PageUpdated;
use Tempest\EventBus\EventHandler;

/** A page got a new path: the old one answers with a 301. */
final readonly class RedirectMovedPages
{
    /** The redirects. */
    public function __construct(
        private Redirects $redirects,
    ) {}

    /** A published page moved: its old path redirects to the new one. */
    #[EventHandler]
    public function __invoke(PageUpdated $event): void
    {
        $changed = $event->before->path !== $event->page->path || $event->before->locale !== $event->page->locale;
        $moved = $changed && $event->before->isPublished();

        if (! $moved) {
            return;
        }

        $this->redirects->pageMoved($event->before->url(), $event->page->url());
    }
}
