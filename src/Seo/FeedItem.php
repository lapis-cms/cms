<?php

declare(strict_types=1);

namespace Lapis\Seo;

use DateTimeImmutable;

/**
 * A single entry in an RSS 2.0 or Atom 1.0 feed.
 */
final readonly class FeedItem
{
    /** All fields of a feed entry; only title and link are required. */
    // @mago-expect lint:excessive-parameter-list named fields of an immutable feed entry value object.
    public function __construct(
        public string $title,
        public string $link,
        public ?string $id = null,
        public ?DateTimeImmutable $published = null,
        public ?DateTimeImmutable $updated = null,
        public ?string $summary = null,
        public ?string $content = null,
        public ?string $author = null,
    ) {}
}
