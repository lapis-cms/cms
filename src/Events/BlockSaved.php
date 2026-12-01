<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A block draft was saved (not yet public). */
final readonly class BlockSaved
{
    /** Where the block is (global, page:12), its name, type and new draft value, and who saved it. */
    public function __construct(
        public string $scope,
        public string $name,
        public string $type,
        public mixed $value,
        public ?int $userId,
    ) {}
}
