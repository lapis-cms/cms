<?php

declare(strict_types=1);

namespace Lapis\Events;

/** An editor submitted drafts for admin review. */
final readonly class ReviewSubmitted
{
    /** The review request's id, scope, optional page id, author user id and optional note. */
    public function __construct(
        public int $id,
        public string $scope,
        public ?int $pageId,
        public int $submittedBy,
        public string $note = '',
    ) {}
}
