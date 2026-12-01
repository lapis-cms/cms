<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

/** Page properties changed. $before holds the old values (e.g. the old path for redirects). */
final readonly class PageUpdated
{
    /** The page as it is now, and as it was. */
    public function __construct(
        public Page $page,
        public Page $before,
    ) {}
}
