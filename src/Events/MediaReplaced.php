<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A file of the media library was replaced by a new one. */
final readonly class MediaReplaced
{
    /** The file as the media library lists it, with its new content. */
    public function __construct(
        /** @var array<string, mixed> */
        public array $file,
    ) {}
}
