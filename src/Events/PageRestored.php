<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

/** A trashed page was restored. */
final readonly class PageRestored
{
    /** The restored page. */
    public function __construct(
        public Page $page,
    ) {}
}
