<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A user account changed: created, role, disabled, enabled, deleted, password, sessions_revoked. */
final readonly class UserChanged
{
    /** Whose account changed, what changed (created, role, disabled, enabled, deleted, password, sessions_revoked), and its detail (a new role). */
    public function __construct(
        public int $userId,
        public string $email,
        public string $change,
        public ?string $detail = null,
    ) {}
}
