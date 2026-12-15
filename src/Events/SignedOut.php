<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A user signed out. */
final readonly class SignedOut
{
    /** Who signed out, and where from. */
    public function __construct(
        public int $userId,
        public string $email,
        public ?string $ip = null,
    ) {}
}
