<?php

declare(strict_types=1);

namespace Lapis\Forms;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Forms\Fields\Checkbox;
use Lapis\Forms\Fields\Date;
use Lapis\Forms\Fields\Email;
use Lapis\Forms\Fields\Number;
use Lapis\Forms\Fields\Radio;
use Lapis\Forms\Fields\Select;
use Lapis\Forms\Fields\Tel;
use Lapis\Forms\Fields\Text;
use Lapis\Forms\Fields\Textarea;
use Lapis\Forms\Fields\Url;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;

use function array_is_list;
use function array_key_exists;
use function filter_var;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function Tempest\Intl\translate;
use function trim;

use const FILTER_VALIDATE_EMAIL;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Stores and hydrates custom forms built in the editor (`custom_forms` table).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods strict validation and hydration for all ten editor-supported form field types.
final readonly class CustomFormRepository
{
    /** Field types available in the visual form builder. */
    public const array FIELD_TYPES = [
        'text',
        'email',
        'textarea',
        'select',
        'radio',
        'checkbox',
        'number',
        'date',
        'tel',
        'url',
    ];

    /** The database connection. */
    public function __construct(
        private Db $db,
    ) {}

    /** Whether a custom form with this slug exists. */
    public function exists(string $name): bool
    {
        return null !== $this->db->value('SELECT 1 FROM custom_forms WHERE name = ?', [$name]);
    }

    /**
     * Finds one custom form's stored record, or null when there is none.
     *
     * @return array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}|null
     */
    public function find(string $name): ?array
    {
        /** @var array{id: int|string, name: string, title: string, definition: string, created_at: string, updated_at: string}|null $row */
        $row = $this->db->first('SELECT id, name, title, definition, created_at, updated_at FROM custom_forms WHERE name = ?', [$name]);

        return null === $row ? null : self::decodeRow($row);
    }

    /** Hydrates one custom form into a Lapis\Forms\Form, or null when there is none. */
    public function findForm(string $name): ?Form
    {
        $record = $this->find($name);

        if (null === $record) {
            return null;
        }

        return self::hydrateForm($record['name'], $record['title'], $record);
    }

    /**
     * Every custom form's stored record, ordered by slug.
     *
     * @return list<array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}>
     */
    public function allRaw(): array
    {
        /** @var list<array{id: int|string, name: string, title: string, definition: string, created_at: string, updated_at: string}> $rows */
        $rows = $this->db->all('SELECT id, name, title, definition, created_at, updated_at FROM custom_forms ORDER BY name ASC');
        $items = [];

        foreach ($rows as $row) {
            $items[] = self::decodeRow($row);
        }

        return $items;
    }

    /**
     * Every custom form hydrated as a Form, keyed by slug.
     *
     * @return array<string, Form>
     */
    public function allForms(): array
    {
        $forms = [];

        foreach ($this->allRaw() as $record) {
            $name = $record['name'];
            $forms[$name] = self::hydrateForm($name, $record['title'], $record);
        }

        return $forms;
    }

    /**
     * Validates and creates a new custom form.
     *
     * @param array<string, mixed> $definition
     * @return array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}
     *
     * @throws InvalidArgumentException
     */
    public function create(string $name, string $title, array $definition): array
    {
        $slug = self::validateName($name);
        [$cleanTitle, $normalized] = self::normalize($title, $definition);
        $now = Db::now();

        $this->db->insert('custom_forms', [
            'name' => $slug,
            'title' => $cleanTitle,
            'definition' => (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (
            $this->find($slug) ?? [
                'id' => 0,
                'name' => $slug,
                'title' => $cleanTitle,
                ...$normalized,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    /**
     * Validates and updates an existing custom form.
     *
     * @param array<string, mixed> $definition
     * @return array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}
     *
     * @throws InvalidArgumentException
     */
    public function update(string $name, string $title, array $definition): array
    {
        $slug = self::validateName($name);
        [$cleanTitle, $normalized] = self::normalize($title, $definition);
        $now = Db::now();

        $this->db->run(
            'UPDATE custom_forms SET title = ?, definition = ?, updated_at = ? WHERE name = ?',
            [
                $cleanTitle,
                (string) json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                $now,
                $slug,
            ],
        );

        return (
            $this->find($slug) ?? [
                'id' => 0,
                'name' => $slug,
                'title' => $cleanTitle,
                ...$normalized,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    /** Deletes a custom form by slug. Returns true when a row was removed. */
    public function delete(string $name): bool
    {
        $exists = $this->exists($name);

        if (! $exists) {
            return false;
        }

        $this->db->run('DELETE FROM custom_forms WHERE name = ?', [$name]);

        return true;
    }

    /**
     * Validates a form slug.
     *
     * @throws InvalidArgumentException
     */
    public static function validateName(string $name): string
    {
        $slug = trim($name);
        $valid = '' !== $slug && mb_strlen($slug) <= 80 && 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $slug);

        if (! $valid) {
            throw new InvalidArgumentException(translate('lapis.http.form_invalid_slug'));
        }

        return $slug;
    }

    /**
     * Validates and normalizes a custom form's title and definition payload.
     *
     * @param array<string, mixed> $definition
     * @return array{0: string, 1: array{submit: ?string, successText: ?string, notify: ?string, fields: list<array{name: string, type: string, label: string, required: bool, help: ?string, options: array<string, string>, showWhen: array<string, scalar|list<scalar>>}>}}
     *
     * @throws InvalidArgumentException
     */
    public static function normalize(string $title, array $definition): array
    {
        $cleanTitle = trim($title);

        if ('' === $cleanTitle || mb_strlen($cleanTitle) > 200) {
            throw new InvalidArgumentException(translate('lapis.http.form_title_required'));
        }

        $submit = self::nullableString($definition['submit'] ?? null, 120);
        $successText = self::nullableString($definition['successText'] ?? null, 2000);
        $notify = self::normalizeNotify($definition['notify'] ?? null);

        /** @var mixed $rawFields */
        $rawFields = $definition['fields'] ?? null;

        if (! is_array($rawFields) || [] === $rawFields) {
            throw new InvalidArgumentException(translate('lapis.http.form_fields_required'));
        }

        $fields = [];
        $seen = [];

        /** @var mixed $rawField */
        foreach ($rawFields as $rawField) {
            if (! is_array($rawField)) {
                throw new InvalidArgumentException(translate('lapis.http.form_field_invalid'));
            }

            $field = self::normalizeField($rawField);

            if (array_key_exists($field['name'], $seen)) {
                throw new InvalidArgumentException(translate('lapis.http.form_duplicate_field', name: $field['name']));
            }

            $seen[$field['name']] = true;
            $fields[] = $field;
        }

        return [
            $cleanTitle,
            [
                'submit' => $submit,
                'successText' => $successText,
                'notify' => $notify,
                'fields' => $fields,
            ],
        ];
    }

    /**
     * Hydrates a decoded custom form record into a standard Lapis\Forms\Form.
     *
     * @param array<string, mixed> $definition
     */
    public static function hydrateForm(string $name, string $title, array $definition): Form
    {
        $fields = [];

        /** @var mixed $rawFields */
        $rawFields = $definition['fields'] ?? [];

        if (is_array($rawFields)) {
            /** @var mixed $item */
            foreach ($rawFields as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $fieldName = is_string($item['name'] ?? null) ? $item['name'] : '';

                if ('' === $fieldName) {
                    continue;
                }

                $fields[$fieldName] = self::hydrateField($item);
            }
        }

        $submit = is_string($definition['submit'] ?? null) && '' !== $definition['submit'] ? $definition['submit'] : null;
        $successText = is_string($definition['successText'] ?? null) && '' !== $definition['successText'] ? $definition['successText'] : null;
        $notify = is_string($definition['notify'] ?? null) && '' !== $definition['notify'] ? [$definition['notify']] : [];

        $form = new Form(
            title: $title,
            fields: $fields,
            submit: $submit,
            successText: $successText,
            notify: $notify,
        );
        $form->name = $name;

        return $form;
    }

    /**
     * @param array<array-key, mixed> $raw
     * @return array{name: string, type: string, label: string, required: bool, help: ?string, options: array<string, string>, showWhen: array<string, scalar|list<scalar>>}
     *
     * @throws InvalidArgumentException
     */
    private static function normalizeField(array $raw): array
    {
        $name = is_string($raw['name'] ?? null) ? trim($raw['name']) : '';
        $validName = '' !== $name && mb_strlen($name) <= 64 && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $name);

        if (! $validName) {
            throw new InvalidArgumentException(translate('lapis.http.form_invalid_field_name', name: '' === $name ? '?' : $name));
        }

        $type = is_string($raw['type'] ?? null) ? trim($raw['type']) : '';

        if (! in_array($type, self::FIELD_TYPES, strict: true)) {
            throw new InvalidArgumentException(translate('lapis.http.form_invalid_field_type', type: '' === $type ? '?' : $type));
        }

        $label = is_string($raw['label'] ?? null) ? trim($raw['label']) : '';

        if ('' === $label || mb_strlen($label) > 200) {
            throw new InvalidArgumentException(translate('lapis.http.form_field_label_required', name: $name));
        }

        $required = ValueType::yes($raw['required'] ?? false);
        $help = self::nullableString($raw['help'] ?? null, 500);
        $options = in_array($type, ['select', 'radio'], strict: true) ? self::normalizeOptions($raw['options'] ?? null) : [];

        if (in_array($type, ['select', 'radio'], strict: true) && [] === $options) {
            throw new InvalidArgumentException(translate('lapis.http.form_field_options_required', name: $name));
        }

        $showWhen = self::normalizeShowWhen($raw['showWhen'] ?? null);

        return [
            'name' => $name,
            'type' => $type,
            'label' => $label,
            'required' => $required,
            'help' => $help,
            'options' => $options,
            'showWhen' => $showWhen,
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function normalizeOptions(mixed $raw): array
    {
        if (! is_array($raw) || [] === $raw) {
            return [];
        }

        $options = [];
        $isList = array_is_list($raw);

        /** @var mixed $value */
        foreach ($raw as $key => $value) {
            if (! is_scalar($value)) {
                continue;
            }

            $label = trim((string) $value);

            if ('' === $label) {
                continue;
            }

            $optKey = $isList ? $label : trim((string) $key);

            if ('' === $optKey) {
                continue;
            }

            $options[$optKey] = $label;
        }

        return $options;
    }

    /**
     * @return array<string, scalar|list<scalar>>
     */
    private static function normalizeShowWhen(mixed $raw): array
    {
        if (! is_array($raw) || [] === $raw) {
            return [];
        }

        $when = [];

        /** @var mixed $expected */
        foreach ($raw as $field => $expected) {
            $validField = is_string($field) && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $field);

            if (! $validField) {
                continue;
            }

            if (is_scalar($expected)) {
                $when[$field] = $expected;

                continue;
            }

            if (! is_array($expected)) {
                continue;
            }

            $list = [];

            /** @var mixed $item */
            foreach ($expected as $item) {
                if (! is_scalar($item)) {
                    continue;
                }

                $list[] = $item;
            }

            if ([] !== $list) {
                $when[$field] = $list;
            }
        }

        return $when;
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function normalizeNotify(mixed $raw): ?string
    {
        if (null === $raw || '' === $raw) {
            return null;
        }

        if (! is_string($raw)) {
            throw new InvalidArgumentException(translate('lapis.common.enter_valid_e_mail_address'));
        }

        $email = trim($raw);

        if ('' === $email) {
            return null;
        }

        if (false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException(translate('lapis.common.enter_valid_e_mail_address'));
        }

        return $email;
    }

    /** Trims an optional string and caps its length, returning null when empty. */
    private static function nullableString(mixed $raw, int $maxLength): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if ('' === $trimmed) {
            return null;
        }

        return mb_strlen($trimmed) > $maxLength ? trim(mb_substr($trimmed, start: 0, length: $maxLength)) : $trimmed;
    }

    /**
     * @param array<array-key, mixed> $item
     */
    private static function hydrateField(array $item): FormField
    {
        $type = is_string($item['type'] ?? null) ? $item['type'] : 'text';
        $label = is_string($item['label'] ?? null) ? $item['label'] : '';
        $required = ValueType::yes($item['required'] ?? false);
        $help = is_string($item['help'] ?? null) && '' !== $item['help'] ? $item['help'] : null;
        $options = self::normalizeOptions($item['options'] ?? []);
        $showWhen = self::normalizeShowWhen($item['showWhen'] ?? []);

        return match ($type) {
            'email' => new Email($label, required: $required, help: $help, showWhen: $showWhen),
            'textarea' => new Textarea($label, required: $required, help: $help, showWhen: $showWhen),
            'select' => new Select($label, options: $options, required: $required, help: $help, showWhen: $showWhen),
            'radio' => new Radio($label, options: $options, required: $required, help: $help, showWhen: $showWhen),
            'checkbox' => new Checkbox($label, required: $required, help: $help, showWhen: $showWhen),
            'number' => new Number($label, required: $required, help: $help, showWhen: $showWhen),
            'date' => new Date($label, required: $required, help: $help, showWhen: $showWhen),
            'tel' => new Tel($label, required: $required, help: $help, showWhen: $showWhen),
            'url' => new Url($label, required: $required, help: $help, showWhen: $showWhen),
            default => new Text($label, required: $required, help: $help, showWhen: $showWhen),
        };
    }

    /**
     * @param array{id: int|string, name: string, title: string, definition: string, created_at: string, updated_at: string} $row
     * @return array{id: int, name: string, title: string, submit: ?string, successText: ?string, notify: ?string, fields: array<array-key, mixed>, created_at: string, updated_at: string}
     */
    private static function decodeRow(array $row): array
    {
        /** @var mixed $decoded */
        $decoded = json_decode($row['definition'], associative: true);
        $def = is_array($decoded) ? $decoded : [];

        return [
            'id' => (int) $row['id'],
            'name' => $row['name'],
            'title' => $row['title'],
            'submit' => is_string($def['submit'] ?? null) ? $def['submit'] : null,
            'successText' => is_string($def['successText'] ?? null) ? $def['successText'] : null,
            'notify' => is_string($def['notify'] ?? null) ? $def['notify'] : null,
            'fields' => is_array($def['fields'] ?? null) ? $def['fields'] : [],
            'created_at' => $row['created_at'],
            'updated_at' => $row['updated_at'],
        ];
    }
}
