<?php

declare(strict_types=1);

namespace Lapis\Data;

use Lapis\Content\PageRepository;
use Lapis\Support\HtmlSanitizer;
use Lapis\Validation\ValueType;

use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_float;
use function is_int;
use function is_object;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function parse_url;
use function pathinfo;
use function preg_match;
use function rawurldecode;
use function str_contains;
use function str_starts_with;
use function strtolower;
use function Tempest\Intl\translate;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PATHINFO_EXTENSION;
use const PHP_URL_PATH;

/**
 * One column of a data table definition. Use the types in Lapis\Data\Columns:
 *
 *   'name' => new Text('Name', required: true),
 *   'price' => new Integer('Price', index: true),
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods a column's cleaning and storage conversion by type: one match per value type.
abstract class Column
{
    /** The column types a data table can have. */
    public const array TYPES = [
        'text',
        'textarea',
        'richtext',
        'slug',
        'integer',
        'decimal',
        'toggle',
        'date',
        'datetime',
        'select',
        'multiselect',
        'tags',
        'image',
        'gallery',
        'file',
        'url',
        'email',
        'reference',
    ];

    /** Set by the table from the column's key. */
    public string $name = '';

    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    /** A column of a data table; the types' own classes (Columns\Text…) fill it in. */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly bool $required = false,
        public readonly mixed $default = null,
        /** @var array<string, string> select / multiselect: value => label */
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
        /** tags: maximum length of a single tag */
        public readonly ?int $maxLength = null,
        /** @var list<string> file: allowed lowercase extensions without leading dot */
        public readonly array $extensions = [],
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

    /**
     * @internal Whether the column holds a list of strings (stored as JSON in SQL).
     *
     * @mutation-free
     */
    public function isList(): bool
    {
        return in_array($this->type, ['multiselect', 'tags', 'gallery'], strict: true);
    }

    /** @internal Converts a clean PHP value to its SQL column representation. */
    public function toStorage(mixed $value): mixed
    {
        if (! $this->isList()) {
            return $value;
        }

        $items = is_array($value) ? array_values(array_filter($value, is_string(...))) : [];

        return (string) json_encode($items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @internal A stored value as PHP reads it: toggles as bool, numbers as int or float, lists as list<string>. */
    public function fromStorage(mixed $stored): mixed
    {
        if ($this->isList()) {
            return self::hydrateList($stored);
        }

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

    /** @internal Whether the column can hold an address (an image, a gallery, a file, a link, text mentioning a file): MediaReferences looks there. */
    public function canHoldAddress(): bool
    {
        return in_array($this->type, ['image', 'gallery', 'file', 'url', 'richtext', 'text', 'textarea'], strict: true);
    }

    /** @internal Whether Records::search() looks in this column. */
    public function isSearchable(): bool
    {
        return in_array($this->type, ['text', 'textarea', 'richtext', 'slug', 'email', 'tags'], strict: true);
    }

    /**
     * @internal Whether Records::filter() and the Data panel filter by this column.
     *
     * @mutation-free
     */
    public function isFilterable(): bool
    {
        return in_array($this->type, ['select', 'multiselect', 'tags', 'toggle', 'date', 'reference'], strict: true);
    }

    /** @return array{0: mixed, 1: ?string} [clean value, error] */
    public function clean(mixed $raw): array
    {
        if ('toggle' === $this->type) {
            return [ValueType::yes($raw) ? 1 : 0, null];
        }

        if ($this->isList()) {
            return $this->cleanList($raw);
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
            'file' => $this->cleanFile($value),
            'richtext' => [HtmlSanitizer::clean($value), null],
            'slug' => [PageRepository::slugify($value), null],
            'text' => [ValueType::Text->clean($value), null],
            default => [ValueType::Multiline->clean($value), null],
        };
    }

    /** @return array{0: mixed, 1: ?string} */
    private function cleanList(mixed $raw): array
    {
        $extracted = self::extractList($raw);

        if (null === $extracted) {
            return [null, translate('lapis.data.invalid_value')];
        }

        return match ($this->type) {
            'multiselect' => $this->cleanMultiSelect($extracted),
            'tags' => $this->cleanTags($extracted),
            'gallery' => $this->cleanGallery($extracted),
            default => [[], null],
        };
    }

    /**
     * @param list<string> $raw
     * @return array{0: list<string>, 1: ?string}
     */
    private function cleanMultiSelect(array $raw): array
    {
        $items = array_values(array_unique(array_filter(array_map(trim(...), $raw), static fn (string $v): bool => '' !== $v)));

        if ([] === $items) {
            return [[], $this->required ? translate('lapis.common.required_field') : null];
        }

        if (null !== $this->max && count($items) > $this->max) {
            return [$items, translate('lapis.data.too_many_items', max: $this->max)];
        }

        foreach ($items as $item) {
            if (! array_key_exists($item, $this->options)) {
                return [$items, translate('lapis.common.choose_one_options')];
            }
        }

        return [$items, null];
    }

    /**
     * @param list<string> $raw
     * @return array{0: list<string>, 1: ?string}
     */
    private function cleanTags(array $raw): array
    {
        $cleaned = [];

        foreach ($raw as $item) {
            /** @var mixed $tag */
            $tag = ValueType::Text->clean($item);

            if (is_string($tag) && '' !== $tag) {
                $cleaned[] = $tag;
            }
        }

        $items = array_values(array_unique($cleaned));

        if ([] === $items) {
            return [[], $this->required ? translate('lapis.common.required_field') : null];
        }

        if (null !== $this->max && count($items) > $this->max) {
            return [$items, translate('lapis.data.too_many_items', max: $this->max)];
        }

        $limit = $this->maxLength ?? 60;

        foreach ($items as $item) {
            if (mb_strlen($item) > $limit) {
                return [$items, translate('lapis.common.too_long_max_max_characters', max: $limit)];
            }
        }

        return [$items, null];
    }

    /**
     * @param list<string> $raw
     * @return array{0: list<string>, 1: ?string}
     */
    private function cleanGallery(array $raw): array
    {
        $candidates = array_values(array_unique(array_filter(array_map(trim(...), $raw), static fn (string $v): bool => '' !== $v)));

        if ([] === $candidates) {
            return [[], $this->required ? translate('lapis.common.required_field') : null];
        }

        if (null !== $this->max && count($candidates) > $this->max) {
            return [$candidates, translate('lapis.data.too_many_items', max: $this->max)];
        }

        $items = [];

        foreach ($candidates as $candidate) {
            if (mb_strlen($candidate) > 500) {
                return [$candidates, translate('lapis.data.too_long')];
            }

            $clean = self::cleanMediaPath($candidate);

            if (null === $clean) {
                return [$candidates, translate('lapis.data.enter_valid_address')];
            }

            $items[] = $clean;
        }

        return [array_values(array_unique($items)), null];
    }

    /** @return array{0: string, 1: ?string} */
    private function cleanFile(string $value): array
    {
        $clean = self::cleanMediaPath($value);

        if (null === $clean) {
            return [$value, translate('lapis.data.enter_valid_address')];
        }

        if ([] !== $this->extensions) {
            $path = (string) parse_url($clean, PHP_URL_PATH);
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

            if ('' === $ext || ! in_array($ext, $this->extensions, strict: true)) {
                return [$clean, translate('lapis.data.file_extension_not_allowed', extensions: implode(', ', $this->extensions))];
            }
        }

        return [$clean, null];
    }

    /** Safe URL for media/files: valid URL and no path traversal segments. */
    private static function cleanMediaPath(string $value): ?string
    {
        /** @var mixed $clean */
        $clean = ValueType::Url->clean($value);

        if (! is_string($clean) || '' === $clean) {
            return null;
        }

        $path = parse_url($clean, PHP_URL_PATH);

        if (! is_string($path) || '' === $path) {
            return null;
        }

        $decoded = rawurldecode($path);
        $hasTraversal = 1 === preg_match('#(^|/)\.\.(/|$)#', $decoded);

        if (str_contains($decoded, '\\') || str_contains($decoded, "\0") || $hasTraversal) {
            return null;
        }

        return $clean;
    }

    /**
     * Parses a list input: PHP array, JSON array string, or comma-separated string.
     *
     * @return list<string>|null null when the input is not a list or string
     */
    private static function extractList(mixed $raw): ?array
    {
        if (null === $raw || '' === $raw) {
            return [];
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ('' === $trimmed) {
                return [];
            }

            if (str_starts_with($trimmed, '[')) {
                /** @var mixed $decoded */
                $decoded = json_decode($trimmed, associative: true);

                if (is_array($decoded)) {
                    return self::extractArray($decoded);
                }
            }

            return explode(',', $trimmed);
        }

        return is_array($raw) ? self::extractArray($raw) : null;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>|null
     */
    private static function extractArray(array $values): ?array
    {
        $items = [];

        /** @var mixed $value */
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                return null;
            }

            $items[] = (string) $value;
        }

        return $items;
    }

    /** @return list<string> */
    private static function hydrateList(mixed $stored): array
    {
        if (is_array($stored)) {
            return array_values(array_filter($stored, is_string(...)));
        }

        if (! is_string($stored) || '' === $stored) {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($stored, associative: true);

        return is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];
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
                'max' => $this->max,
                'maxLength' => $this->maxLength,
                'extensions' => [] === $this->extensions ? null : $this->extensions,
                'help' => null === $this->help ? null : translate($this->help),
                'from' => $this->from,
                'table' => $this->table,
            ],
            static fn (mixed $v): bool => null !== $v && false !== $v,
        );
    }
}
