<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A user account changed: created, role, disabled, enabled, deleted, password. */
final readonly class UserChanged
{
    /** Whose account changed, what changed (created, role, disabled, enabled, deleted, password), and its detail (a new role). */
    public function __construct(
        public int $userId,
        public string $email,
        public string $change,
        public ?string $detail = null,
    ) {}
}
