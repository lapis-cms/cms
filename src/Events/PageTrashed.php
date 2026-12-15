<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

/** A page was moved to the trash. */
final readonly class PageTrashed
{
    /** The page as trashed. */
    public function __construct(
        public Page $page,
    ) {}
}
