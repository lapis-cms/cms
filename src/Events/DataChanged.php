<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A record of a data table was created, updated, deleted, or the table was reordered. */
final readonly class DataChanged
{
    /** The table, the record (none for a reordering), and what happened to it. */
    public function __construct(
        public string $table,
        public ?int $id,
        /** created | updated | deleted | reordered */
        public string $change,
    ) {}
}
