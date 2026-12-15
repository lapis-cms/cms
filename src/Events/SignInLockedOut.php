<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A sign-in attempt was blocked by login throttling (per account or per IP). */
final readonly class SignInLockedOut
{
    /** The attempted e-mail address, client IP, and which limit triggered ('account' or 'ip'). */
    public function __construct(
        public string $email,
        public ?string $ip = null,
        public string $scope = 'account',
    ) {}
}
