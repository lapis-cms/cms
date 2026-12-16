<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Validation\ValueType;

use function array_key_exists;
use function array_map;
use function in_array;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;
use function mb_strlen;
use function Tempest\Intl\translate;

/**
 * One field of a form definition. Use the types in Lapis\Forms\Fields:
 *
 *   'name' => new Text('Your name', required: true, autocomplete: 'name'),
 *   'email' => new Email('Your e-mail', required: true),
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity one field's validation by type and its showWhen condition.
abstract class FormField
{
    /** Set by the form from the field's key. */
    public string $name = '';

    /** A form field; the types' own classes (Fields\Text…) fill it in. */
    // @mago-expect lint:excessive-parameter-list a form field's options, filled in by its type's own class (Fields\Text…).
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly bool $required = false,
        public readonly ?int $max = null,
        public readonly ?string $placeholder = null,
        public readonly ?string $help = null,
        /** @var array<array-key, string> value => label (select, radio); PHP keeps "1" as 1 */
        public readonly array $options = [],
        public readonly int $rows = 4,
        public readonly ?string $autocomplete = null,
        /**
         * Shown (and validated) only when the other fields match: ['type' => 'business'],
         * ['plan' => ['pro', 'enterprise']] (one of them), ['subscribe' => true] (ticked).
         *
         * @var array<string, scalar|list<scalar>>
         */
        public array $showWhen = [],
    ) {}

    /**
     * The same as the showWhen: argument: new Text('Company')->showWhen(['type' => 'business']).
     *
     * @param array<string, scalar|list<scalar>> $when
     */
    public function showWhen(array $when): static
    {
        $this->showWhen = $when;

        return $this;
    }

    /**
     * Whether submitted values match a showWhen condition: every named field, true/false for ticked or not, a list for one of them.
     *
     * @param array<string, scalar|list<scalar>> $when
     * @param array<array-key, mixed> $input
     *
     * @pure
     */
    public static function matches(array $when, array $input): bool
    {
        foreach ($when as $name => $expected) {
            /** @var mixed $value */
            $value = $input[$name] ?? null;
            $text = is_scalar($value) ? (string) $value : null;

            $matched = match (true) {
                is_bool($expected) => ValueType::yes($value) === $expected,
                is_array($expected) => null !== $text && in_array($text, array_map(strval(...), $expected), strict: true),
                default => $text === (string) $expected,
            };

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cleans and validates one submitted value.
     *
     * @return array{0: mixed, 1: ?string} [value, error]
     */
    public function validate(mixed $raw): array
    {
        if ('checkbox' === $this->type) {
            $checked = ValueType::yes($raw);

            return [$checked, $this->required && ! $checked ? translate('lapis.forms.please_tick_box') : null];
        }

        $value = is_string($raw) ? (string) ValueType::Multiline->clean($raw) : '';

        if ('textarea' !== $this->type) {
            $value = (string) ValueType::Text->clean($value);
        }

        if ('' === $value) {
            return ['', $this->required ? translate('lapis.forms.please_fill_in_field') : null];
        }

        $max = $this->max ?? ('textarea' === $this->type ? 5000 : 200);

        if (mb_strlen($value) > $max) {
            return [$value, translate('lapis.forms.at_most_max_characters', max: $max)];
        }

        // The rules are ValueType's; the messages are for the visitor. The value is kept as typed (the e-mail goes out as entered).
        [$valid, $message] = match ($this->type) {
            'email' => [ValueType::Email->rule()->isValid($value), 'lapis.forms.not_look_like_valid_e'],
            'tel' => [ValueType::Phone->rule()->isValid($value), 'lapis.forms.not_look_like_valid_phone'],
            'url' => [ValueType::WebAddress->rule()->isValid($value), 'lapis.forms.enter_full_web_address_https'],
            'number' => [ValueType::Decimal->rule()->isValid($value), 'lapis.common.enter_number'],
            'date' => [ValueType::Date->rule()->isValid($value), 'lapis.forms.enter_valid_date'],
            'select', 'radio' => [array_key_exists($value, $this->options), 'lapis.common.choose_one_options'],
            default => [true, ''],
        };

        return [$value, $valid ? null : translate($message)];
    }
}
