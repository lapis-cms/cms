<?php

declare(strict_types=1);

namespace Lapis\Events;

/** Pages were put in a new order (the menu follows it). */
final readonly class PagesReordered
{
    /** The page ids in their new order. */
    public function __construct(
        /** @var list<int> page ids, in their new order */
        public array $ids,
    ) {}
}
