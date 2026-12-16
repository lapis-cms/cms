<?php

declare(strict_types=1);

namespace Lapis\Data;

use Lapis\Content\PageRepository;
use Lapis\Support\HtmlSanitizer;
use Lapis\Validation\ValueType;

use function array_filter;
use function array_key_exists;
use function in_array;
use function is_array;
use function is_object;
use function is_scalar;
use function is_string;
use function mb_strlen;
use function Tempest\Intl\translate;
use function trim;

/**
 * One column of a data table definition. Use the types in Lapis\Data\Columns:
 *
 *   'name' => new Text('Name', required: true),
 *   'price' => new Integer('Price', index: true),
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity a column's cleaning by type: one match per value type.
abstract class Column
{
    /** The column types a data table can have. */
    public const array TYPES = ['text', 'textarea', 'richtext', 'slug', 'integer', 'decimal', 'toggle', 'date', 'datetime', 'select', 'image', 'url', 'email', 'reference'];

    /** Set by the table from the column's key. */
    public string $name = '';

    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    /** A column of a data table; the types' own classes (Columns\Text…) fill it in. */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly bool $required = false,
        public readonly mixed $default = null,
        /** @var array<string, string> select: value => label */
        public readonly array $options = [],
        public readonly ?int $max = null,
        public readonly bool $unique = false,
        public readonly bool $index = false,
        /** slug: the column it is made from */
        public readonly ?string $from = null,
        public readonly ?string $help = null,
        /** reference: the data table it points at */
        public readonly ?string $table = null,
        /** reference: the column of the target table shown in pickers (its title column when null) */
        public readonly ?string $display = null,
    ) {}

    /** The column's SQL type. */
    public function sqlType(): string
    {
        return match ($this->type) {
            'integer', 'toggle', 'reference' => 'INTEGER',
            'decimal' => 'REAL',
            default => 'TEXT',
        };
    }

    /** @internal A stored value as PHP reads it: toggles as bool, numbers as int or float. */
    public function fromStorage(mixed $stored): mixed
    {
        if (null === $stored) {
            return null;
        }

        return match ($this->type) {
            'toggle' => ValueType::yes($stored),
            'integer', 'reference' => is_scalar($stored) ? (int) $stored : null,
            'decimal' => is_scalar($stored) ? (float) $stored : null,
            default => $stored,
        };
    }

    /** @internal Whether the column can hold an address (an image, a link, text mentioning a file): MediaReferences looks there. */
    public function canHoldAddress(): bool
    {
        return in_array($this->type, ['image', 'url', 'richtext', 'text', 'textarea'], strict: true);
    }

    /** @internal Whether Records::search() looks in this column. */
    public function isSearchable(): bool
    {
        return in_array($this->type, ['text', 'textarea', 'richtext', 'slug', 'email'], strict: true);
    }

    /**
     * @internal Whether Records::filter() and the Data panel filter by this column.
     *
     * @mutation-free
     */
    public function isFilterable(): bool
    {
        return in_array($this->type, ['select', 'toggle', 'date', 'reference'], strict: true);
    }

    /** @return array{0: mixed, 1: ?string} [clean value, error] */
    public function clean(mixed $raw): array
    {
        if ('toggle' === $this->type) {
            return [ValueType::yes($raw) ? 1 : 0, null];
        }

        if (null === $raw || '' === $raw || is_string($raw) && trim($raw) === '') {
            return [null, $this->required ? translate('lapis.common.required_field') : null];
        }

        if (is_array($raw) || is_object($raw)) {
            return [null, translate('lapis.data.invalid_value')];
        }

        $value = trim((string) $raw);

        if (mb_strlen($value) > ($this->max ?? ('richtext' === $this->type || 'textarea' === $this->type ? 100_000 : 500))) {
            return [$value, translate('lapis.data.too_long')];
        }

        return match ($this->type) {
            // The rules are ValueType's; the messages are for the editor.
            'integer', 'reference' => self::checked(ValueType::Integer, $value, translate('lapis.data.enter_whole_number')),
            'decimal' => self::checked(ValueType::Decimal, $value, translate('lapis.common.enter_number')),
            'date' => self::checked(ValueType::Date, $value, translate('lapis.data.enter_date_yyyy_mm_dd')),
            'datetime' => self::checked(ValueType::DateTime, $value, translate('lapis.data.enter_valid_date_time')),
            'select' => array_key_exists($value, $this->options) ? [$value, null] : [$value, translate('lapis.common.choose_one_options')],
            'email' => self::checked(ValueType::Email, $value, translate('lapis.common.enter_valid_e_mail_address')),
            'url', 'image' => self::checked(ValueType::Url, $value, translate('lapis.data.enter_valid_address')),
            'richtext' => [HtmlSanitizer::clean($value), null],
            'slug' => [PageRepository::slugify($value), null],
            'text' => [ValueType::Text->clean($value), null],
            default => [ValueType::Multiline->clean($value), null],
        };
    }

    /** @return array{0: mixed, 1: ?string} the clean value, or the value as typed with the message */
    private static function checked(ValueType $type, string $value, string $message): array
    {
        /** @var mixed $clean */
        $clean = $type->clean($value);

        return null === $clean ? [$value, $message] : [$clean, null];
    }

    /**
     * For the editor (field definitions are shown like settings fields).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter(
            [
                'name' => $this->name,
                'type' => $this->type,
                'label' => translate($this->label),
                'required' => $this->required,
                'default' => $this->default,
                'options' => [] === $this->options ? null : $this->options,
                'help' => null === $this->help ? null : translate($this->help),
                'from' => $this->from,
                'table' => $this->table,
            ],
            static fn (mixed $v): bool => null !== $v && false !== $v,
        );
    }
}
