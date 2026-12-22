<?php

declare(strict_types=1);

namespace Lapis\Events;

/** An admin requested changes on a review request; drafts stay unpublished. */
final readonly class ReviewRejected
{
    /** The review request's id, scope, optional page id, reviewer user id and feedback note. */
    public function __construct(
        public int $id,
        public string $scope,
        public ?int $pageId,
        public int $reviewedBy,
        public string $note = '',
    ) {}
}
