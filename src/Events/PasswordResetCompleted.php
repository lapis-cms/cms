<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A user completed a password reset using a one-time reset link. */
final readonly class PasswordResetCompleted
{
    /** Whose password was reset, and the client IP if known. */
    public function __construct(
        public int $userId,
        public string $email,
        public ?string $ip = null,
    ) {}
}
