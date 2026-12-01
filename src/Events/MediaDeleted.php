<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A file was deleted from the media library. */
final readonly class MediaDeleted
{
    /** The file as the media library listed it. */
    public function __construct(
        /** @var array<string, mixed> */
        public array $file,
    ) {}
}
