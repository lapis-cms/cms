<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A password reset link was requested from the sign-in form. */
final readonly class PasswordResetRequested
{
    /** The requested e-mail address and client IP. */
    public function __construct(
        public string $email,
        public ?string $ip = null,
    ) {}
}
