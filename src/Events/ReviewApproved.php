<?php

declare(strict_types=1);

namespace Lapis\Events;

/** An admin approved a review request and published its drafts. */
final readonly class ReviewApproved
{
    /** The review request's id, scope, optional page id, reviewer user id, optional note and published block count. */
    // @mago-expect lint:excessive-parameter-list event payload with review metadata and published block count.
    public function __construct(
        public int $id,
        public string $scope,
        public ?int $pageId,
        public int $reviewedBy,
        public string $note = '',
        public int $published = 0,
    ) {}
}
