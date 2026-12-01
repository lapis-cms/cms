<?php

declare(strict_types=1);

namespace Lapis\Events;

/** Drafts were discarded. */
final readonly class DraftsDiscarded
{
    /** How many drafts went, the scopes they were in, and who discarded them. */
    public function __construct(
        public int $count,
        /** @var list<string> */
        public array $scopes,
        public ?int $userId,
    ) {}
}
