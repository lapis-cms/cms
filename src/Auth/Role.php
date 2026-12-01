<?php

declare(strict_types=1);

namespace Lapis\Auth;

use function array_combine;
use function array_map;
use function in_array;
use function Tempest\Intl\translate;

/**
 * What a signed-in user may do. Admins can do everything; editors work on
 * the content (pages, blocks, publishing, media, data, form submissions).
 */
enum Role: string
{
    /** Everything: content, settings, users, redirects and the log. */
    case Admin = 'admin';
    /** Content: pages, blocks, media, data and form submissions. */
    case Editor = 'editor';

    /** Abilities only admins have. */
    public const array ADMIN_ONLY = ['settings', 'users', 'redirects', 'log'];

    /** Whether the role may do something of ADMIN_ONLY (everything else every role may). */
    public function can(string $ability): bool
    {
        return self::Admin === $this || ! in_array($ability, self::ADMIN_ONLY, strict: true);
    }

    /** The role's name in the editor's language. */
    public function label(): string
    {
        return match ($this) {
            self::Admin => translate('lapis.common.admin'),
            self::Editor => translate('lapis.common.editor'),
        };
    }

    /** @return array<string, bool> ability => allowed, for the editor */
    public function abilities(): array
    {
        return array_combine(self::ADMIN_ONLY, array_map($this->can(...), self::ADMIN_ONLY));
    }
}
