<?php

declare(strict_types=1);

use Lapis\Validation\ValueType;

/*
 * The value rules shared by settings, data columns and form fields: what each
 * accepts, and its canonical form. null = not a valid value.
 */

it('cleans values to their canonical form, or null when invalid', function (ValueType $type, mixed $value, mixed $clean) {
    expect($type->clean($value))->toBe($clean);
})->with([
    'text: one line' => [ValueType::Text, "  a \n\t b  ", 'a b'],
    'multiline: no \r' => [ValueType::Multiline, "  a\r\nb  ", "a\nb"],

    'email' => [ValueType::Email, ' anna@example.com ', 'anna@example.com'],
    'email: no domain' => [ValueType::Email, 'anna@', null],
    'email: not a string' => [ValueType::Email, ['a@b.hu'], null],

    'url: relative' => [ValueType::Url, ' /contact ', '/contact'],
    'url: https' => [ValueType::Url, 'https://example.com', 'https://example.com'],
    'url: javascript' => [ValueType::Url, "java\tscript:alert(1)", null],
    'web address: full https' => [ValueType::WebAddress, 'https://example.com/a?b=1', 'https://example.com/a?b=1'],
    'web address: relative is not one' => [ValueType::WebAddress, '/contact', null],
    'web address: ftp is not one' => [ValueType::WebAddress, 'ftp://example.com', null],

    'date' => [ValueType::Date, '2026-11-27', '2026-11-27'],
    'date: other format' => [ValueType::Date, '27.11.2026', null],
    'date: a day that does not exist' => [ValueType::Date, '2026-02-31', null],
    'date: the epoch is a date' => [ValueType::Date, '1970-01-01', '1970-01-01'],
    'datetime: the epoch too' => [ValueType::DateTime, '1970-01-01 00:00:00 UTC', '1970-01-01 00:00:00'],
    'datetime: stored in UTC' => [ValueType::DateTime, '2026-11-27 10:00:00 +01:00', '2026-11-27 09:00:00'],
    'datetime: nonsense' => [ValueType::DateTime, 'soon', null],

    'time: padded' => [ValueType::Time, ' 9:05 ', '09:05'],
    'time: 24:00 is none' => [ValueType::Time, '24:00', null],
    'time: no colon is none' => [ValueType::Time, '0905', null],

    'color' => [ValueType::Color, '#c2410c', '#c2410c'],
    'color: short' => [ValueType::Color, '#fff', '#fff'],
    'color: 5 digits are none' => [ValueType::Color, '#12345', null],
    'color: with alpha' => [ValueType::Color, '#c2410c80', '#c2410c80'],
    'color: no #' => [ValueType::Color, 'c2410c', null],

    'integer' => [ValueType::Integer, '42', 42],
    'integer: not whole' => [ValueType::Integer, '4.5', null],
    'integer: words' => [ValueType::Integer, 'four', null],
    'decimal: comma' => [ValueType::Decimal, '3,5', 3.5],
    'decimal: point' => [ValueType::Decimal, '3.25', 3.25],
    'decimal: words' => [ValueType::Decimal, 'three', null],

    'phone' => [ValueType::Phone, '+36 1 234 5678', '+36 1 234 5678'],
    'phone: letters' => [ValueType::Phone, 'call me', null],
]);

it('checks a value with a Tempest validation rule', function () {
    expect(ValueType::Email->rule())
        ->toBeInstanceOf(Tempest\Validation\Rule::class)
        ->and(ValueType::Email->rule()->isValid('anna@example.com'))
        ->toBeTrue()
        ->and(ValueType::Integer->rule())
        ->toBeInstanceOf(Tempest\Validation\Rules\IsInteger::class);
});
