<?php

declare(strict_types=1);

namespace Lapis\Validation\Rules;

use Attribute;
use Override;
use Tempest\Validation\Rule;

use function is_numeric;
use function is_string;
use function str_replace;

/** @internal A number, with a decimal point or comma ("3,5"); Tempest's IsNumeric takes digits only. */
#[Attribute]
final readonly class IsDecimal implements Rule
{
    /** Whether the value passes this rule. */
    #[Override]
    public function isValid(mixed $value): bool
    {
        return is_string($value) && is_numeric(str_replace(',', replace: '.', subject: $value));
    }
}
