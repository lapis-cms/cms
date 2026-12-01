<?php

declare(strict_types=1);

namespace Lapis\Events;

use function array_intersect;

/** A file's alt text, caption or focus point was changed in the media library. */
final readonly class MediaUpdated
{
    /** The file, and which of its details changed. */
    public function __construct(
        /** @var array<string, mixed> the file as the media library lists it */
        public array $file,
        /** @var list<string> the changed fields: alt, caption, focus_x, focus_y */
        public array $changed,
    ) {}

    /**
     * A moved focus point changes how pages crop the image.
     *
     * @mutation-free
     */
    public function movedFocus(): bool
    {
        return [] !== array_intersect($this->changed, ['focus_x', 'focus_y']);
    }
}
