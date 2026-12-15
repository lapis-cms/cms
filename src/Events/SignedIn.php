<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A user signed in. */
final readonly class SignedIn
{
    /** Who signed in, and where from. */
    public function __construct(
        public int $userId,
        public string $email,
        public ?string $ip = null,
        public ?string $userAgent = null,
    ) {}
}
