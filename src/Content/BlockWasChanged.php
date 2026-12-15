<?php

declare(strict_types=1);

namespace Lapis\Content;

use RuntimeException;

/**
 * A draft save that started from an older version of the block: someone else
 * saved it in between. Carries what is stored now, for the editor's conflict dialog.
 */
final class BlockWasChanged extends RuntimeException
{
    /** The stored version, its value (draft or published, decoded), who saved it last and when (UTC). */
    public function __construct(
        public readonly int $version,
        public readonly mixed $value,
        public readonly ?string $updatedBy,
        public readonly ?string $updatedAt,
    ) {
        parent::__construct("The block was changed meanwhile (now version {$version}).");
    }
}
