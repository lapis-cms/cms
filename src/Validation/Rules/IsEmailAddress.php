<?php

declare(strict_types=1);

namespace Lapis\Validation\Rules;

use Attribute;
use Override;
use Tempest\Validation\Rule;

use function filter_var;
use function is_string;

use const FILTER_VALIDATE_EMAIL;

/**
 * @internal An e-mail address by PHP's filter (FILTER_VALIDATE_EMAIL).
 * Tempest's IsEmail checks by the RFC (egulias) and accepts more, such as
 * addresses without a dot in the domain.
 */
#[Attribute]
final readonly class IsEmailAddress implements Rule
{
    /** Whether the value passes this rule. */
    #[Override]
    public function isValid(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }
}
