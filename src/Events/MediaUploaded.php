<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A file was stored in the media library. */
final readonly class MediaUploaded
{
    /** @param array{id: int, url: string, name: string, mime: string, size: int, width: ?int, height: ?int, ...} $file */
    public function __construct(
        public array $file,
    ) {}
}
