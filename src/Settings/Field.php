<?php

declare(strict_types=1);

namespace Lapis\Settings;

use JsonSerializable;
use Lapis\Validation\ValueType;
use Override;

use function array_key_exists;
use function is_array;
use function is_scalar;
use function Tempest\Intl\translate;
use function trim;

/**
 * One global setting, shown as a form field in the toolbar's Settings panel.
 * Use the types in Lapis\Settings\Fields, in lapis.config.php:
 *
 *   settings: [
 *       'site_name' => new Text('Site name', default: 'Lapis'),
 *       'accent' => new Color('Accent color', default: '#c2410c'),
 *       'menu' => new Menu('Main menu', default: [['label' => 'Home', 'url' => '/']]),
 *   ],
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity one cleaning rule per field type, in one match.
abstract class Field implements JsonSerializable
{
    /** The group of a field that names none (a key: shown in the site's language). */
    public const string GENERAL = 'lapis.settings.general';

    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    /** The field's type, label, default, help text, group, a select's options, and the fields of a row. */
    public function __construct(
        public readonly string $type,
        public readonly string $label,
        public readonly mixed $default = null,
        public readonly ?string $help = null,
        /** The group in the Settings panel (plugins get their own). */
        public protected(set) string $group = self::GENERAL,
        /** @var array<array-key, string> select: value => label (PHP makes a key like '17' an int) */
        public readonly array $options = [],
        /** @var array<string, Field> rows: the fields of one row */
        public readonly array $fields = [],
        /** Multilingual sites: the value can differ per content language (falls back to the default language's). */
        public readonly bool $translatable = false,
    ) {}

    /** The same field in another group of the Settings panel. */
    public function inGroup(string $group): static
    {
        $copy = clone $this;
        $copy->group = $group;

        return $copy;
    }

    /** A value as the field stores it: an invalid one becomes the default. */
    public function normalize(mixed $value): mixed
    {
        return match ($this->type) {
            'toggle' => ValueType::yes($value),
            'list' => $this->rows($value),
            'select' => is_scalar($value) && array_key_exists((string) $value, $this->options) ? (string) $value : $this->default,
            // An invalid value is the field's default (ValueType holds the rules).
            'text' => null === $value ? null : ValueType::Text->clean($value) ?? $this->default,
            'textarea' => null === $value ? null : ValueType::Multiline->clean($value) ?? $this->default,
            'email' => ValueType::Email->clean($value) ?? $this->default,
            'color' => ValueType::Color->clean($value) ?? $this->default,
            'time' => ValueType::Time->clean($value) ?? $this->default,
            // No javascript: and the like in links and image addresses.
            'url', 'image' => ValueType::Url->clean($value) ?? $this->default,
            default => is_scalar($value) ? trim((string) $value) : null,
        };
    }

    /** @return list<array<string, mixed>> each row with this field's own fields, normalized */
    private function rows(mixed $value): array
    {
        $rows = [];

        /** @var mixed $row */
        foreach (is_array($value) ? $value : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $clean = [];

            foreach ($this->fields as $key => $field) {
                $clean[$key] = $field->normalize($row[$key] ?? null);
            }

            $rows[] = $clean;
        }

        return $rows;
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'type' => $this->type,
            // Built-in names (groups, menu fields) are translated; a site's own pass through unchanged.
            'label' => translate($this->label),
            'default' => $this->default,
            'help' => null === $this->help ? null : translate($this->help),
            'group' => translate($this->group),
            'options' => $this->options,
            'fields' => $this->fields,
            'translatable' => $this->translatable,
        ];
    }
}
