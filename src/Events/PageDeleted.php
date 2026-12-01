<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

final readonly class PageDeleted
{
    /** The page as it was. */
    public function __construct(
        public Page $page,
    ) {}
}
