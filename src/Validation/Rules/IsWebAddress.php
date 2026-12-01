<?php

declare(strict_types=1);

namespace Lapis\Validation\Rules;

use Attribute;
use Override;
use Tempest\Validation\Rule;

use function filter_var;
use function is_string;
use function preg_match;

use const FILTER_VALIDATE_URL;

/**
 * @internal A full http(s) address, as a visitor types one into a form
 * (no /path: it would mean nothing outside this site).
 */
#[Attribute]
final readonly class IsWebAddress implements Rule
{
    /** Whether the value passes this rule. */
    #[Override]
    public function isValid(mixed $value): bool
    {
        return is_string($value) && preg_match('#^https?://#i', $value) === 1 && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }
}
