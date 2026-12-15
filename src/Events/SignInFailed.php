<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A sign-in attempt failed (wrong password, unknown address, or disabled account). */
final readonly class SignInFailed
{
    /** The attempted e-mail address and client IP. */
    public function __construct(
        public string $email,
        public ?string $ip = null,
    ) {}
}
