<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

/** A page record was created (editor, console or code). */
final readonly class PageCreated
{
    /** The new page. */
    public function __construct(
        public Page $page,
    ) {}
}
