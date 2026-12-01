<?php

declare(strict_types=1);

namespace Lapis\Validation\Rules;

use Attribute;
use Lapis\Support\SafeUrl;
use Override;
use Tempest\Validation\Rule;

use function is_string;

/**
 * @internal An address safe for href and src: relative, http(s), mailto or tel
 * (Lapis\Support\SafeUrl). A link an editor sets, so a /path counts.
 */
#[Attribute]
final readonly class IsSafeUrl implements Rule
{
    /** Whether the value passes this rule. */
    #[Override]
    public function isValid(mixed $value): bool
    {
        return is_string($value) && SafeUrl::isSafe($value);
    }
}
