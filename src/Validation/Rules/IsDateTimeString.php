<?php

declare(strict_types=1);

namespace Lapis\Validation\Rules;

use Attribute;
use Override;
use Tempest\Validation\Rule;

use function is_string;
use function strtotime;

/** @internal A date and time PHP can read ("2026-11-27 10:00", with or without a zone). */
#[Attribute]
final readonly class IsDateTimeString implements Rule
{
    /** Whether the value passes this rule. */
    #[Override]
    public function isValid(mixed $value): bool
    {
        return is_string($value) && strtotime($value) !== false;
    }
}
