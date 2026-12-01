<?php

declare(strict_types=1);

namespace Lapis\Validation;

use Lapis\Support\SafeUrl;
use Lapis\Validation\Rules\IsDateTimeString;
use Lapis\Validation\Rules\IsDecimal;
use Lapis\Validation\Rules\IsEmailAddress;
use Lapis\Validation\Rules\IsSafeUrl;
use Lapis\Validation\Rules\IsWebAddress;
use Tempest\Validation\Rule;
use Tempest\Validation\Rules\HasDateTimeFormat;
use Tempest\Validation\Rules\IsHexColor;
use Tempest\Validation\Rules\IsInteger;
use Tempest\Validation\Rules\IsString;
use Tempest\Validation\Rules\MatchesRegEx;

use function gmdate;
use function in_array;
use function is_numeric;
use function is_scalar;
use function preg_replace;
use function str_pad;
use function str_replace;
use function strtotime;
use function trim;

use const STR_PAD_LEFT;

/**
 * @internal What a value of each kind may be, and its canonical form: one
 * place for settings (Settings\Field), data columns (Data\Column) and form
 * fields (Forms\FormField). Each of them decides what an invalid value means
 * there (the default, or a message for an editor or a visitor) and keeps its
 * own required and length checks.
 *
 * The check is a Tempest validation rule (rule()); clean() also brings a
 * valid value to its stored form, the way a Tempest caster does.
 */
enum ValueType
{
    /** One line: runs of whitespace become one space. */
    case Text;
    /** Several lines, without \r. */
    case Multiline;
    /** By PHP's e-mail filter. */
    case Email;
    /** A link an editor sets: a /path, http(s), mailto or tel; no javascript: and the like. */
    case Url;
    /** A full http(s) address, as a visitor types one. */
    case WebAddress;
    /** YYYY-MM-DD, a day that exists (Tempest's HasDateTimeFormat). */
    case Date;
    /** Stored as "Y-m-d H:i:s" in UTC. */
    case DateTime;
    /** A time of day, stored as HH:MM. */
    case Time;
    /** #rgb, #rgba, #rrggbb or #rrggbbaa (Tempest's IsHexColor). */
    case Color;
    /** A whole number (Tempest's IsInteger). */
    case Integer;
    /** With a decimal point or comma. */
    case Decimal;
    /** Digits, spaces and + ( ) / . -, 6 to 25 of them. */
    case Phone;

    /** The Tempest validation rule that decides whether a (trimmed) value is of this kind. */
    public function rule(): Rule
    {
        return match ($this) {
            self::Text, self::Multiline => new IsString(),
            self::Email => new IsEmailAddress(),
            self::Url => new IsSafeUrl(),
            self::WebAddress => new IsWebAddress(),
            self::Date => new HasDateTimeFormat('Y-m-d'),
            self::DateTime => new IsDateTimeString(),
            self::Time => new MatchesRegEx('/^([01]?\d|2[0-3]):[0-5]\d$/'),
            self::Color => new IsHexColor(),
            self::Integer => new IsInteger(),
            self::Decimal => new IsDecimal(),
            self::Phone => new MatchesRegEx('/^[+()\d\s\/.-]{6,25}$/'),
        };
    }

    /**
     * A yes/no value as a form, JSON, a setting or the database gives it:
     * true, 1, '1', 'on', 'yes' or 'true' is yes, anything else no.
     * @pure
     */
    public static function yes(mixed $value): bool
    {
        return in_array($value, [true, 1, '1', 'on', 'yes', 'true'], strict: true);
    }

    /** The value in its canonical form, or null when it is not one of this kind. */
    public function clean(mixed $value): mixed
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        $valid = $this->rule()->isValid($value);

        if (! $valid) {
            return null;
        }

        return match ($this) {
            self::Text => trim(preg_replace('/\s+/u', replacement: ' ', subject: $value) ?? ''),
            self::Multiline => str_replace("\r", replace: '', subject: $value),
            self::Url => SafeUrl::normalize($value),
            self::DateTime => gmdate('Y-m-d H:i:s', (int) strtotime($value)),
            // H:MM or HH:MM by now: padding gives HH:MM.
            self::Time => str_pad($value, length: 5, pad_string: '0', pad_type: STR_PAD_LEFT),
            self::Integer => (int) $value,
            self::Decimal => self::decimal(str_replace(',', replace: '.', subject: $value)),
            default => $value,
        };
    }

    /** A checked decimal ("12.5", "-3"), as a number. */
    private static function decimal(string $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
