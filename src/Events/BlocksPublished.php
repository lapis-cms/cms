<?php

declare(strict_types=1);

namespace Lapis\Events;

/** Drafts went live. $scopes: the scopes that had drafts ('global', 'page:12', …). */
final readonly class BlocksPublished
{
    /** @param list<string> $scopes */
    public function __construct(
        public int $count,
        public array $scopes,
        public ?int $userId,
    ) {}
}
