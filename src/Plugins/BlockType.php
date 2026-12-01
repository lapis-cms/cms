<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use Closure;
use JsonSerializable;
use Lapis\Settings\Field;
use Override;

use function array_filter;
use function array_values;
use function is_array;
use function Tempest\Intl\translate;

/**
 * A block type contributed by a plugin, used as <x-block type="…" name="…">.
 *
 * - render:   fn (mixed $value, array $attributes): string – inner HTML when the
 *             block has a stored value (escape what you output!);
 * - fields:   how editors edit it, with the settings field types: one field
 *             (e.g. new Rows(…), the value is its value) or ['key' => field, …]
 *             (the value is an array of those keys). The editor shows them in
 *             its own panel, no JavaScript needed; saved values are cleaned by
 *             the field types (a Time is "HH:MM" or nothing).
 * - sanitize: fn (mixed $value): mixed – runs on every save and display, after
 *             the fields' own cleaning. Whatever it returns is stored; null
 *             stores nothing.
 * - editor:   path of an ES module that calls lapis.registerBlockType('…',
 *             { edit(el, value) { … } }), for an editing UI fields cannot give.
 *             It wins over fields.
 * - tag:      default wrapper element.
 *
 *   new BlockType(
 *       label: 'Opening hours',
 *       fields: new Rows('Opening hours', fields: ['days' => new Text('Days'), 'open' => new Time('Opens')]),
 *       render: Hours::render(...),
 *   )
 */
final readonly class BlockType implements JsonSerializable
{
    /**
     * @param Closure(mixed, array<string, mixed>): string $render
     * @param ?Closure(mixed): mixed $sanitize
     * @param Field|array<string, Field>|null $fields
     */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments: only render is needed.
    public function __construct(
        public Closure $render,
        public ?Closure $sanitize = null,
        public ?string $editor = null,
        public string $tag = 'div',
        public string $label = '',
        public Field|array|null $fields = null,
    ) {}

    /** The value as stored and rendered: cleaned by the fields, then by sanitize. */
    public function clean(mixed $value): mixed
    {
        return $this->sanitized($this->cleanByFields($value));
    }

    /** The fields' own cleaning: one field's normalize(), or every keyed field's. */
    private function cleanByFields(mixed $value): mixed
    {
        if ($this->fields instanceof Field) {
            return self::cleanField($this->fields, $value);
        }

        return null === $this->fields ? $value : self::cleanKeyed($this->fields, is_array($value) ? $value : []);
    }

    /** The block type's sanitize callback, if it has one. */
    private function sanitized(mixed $value): mixed
    {
        return null === $this->sanitize ? $value : ($this->sanitize)($value);
    }

    /** One field; a list keeps only the rows with something in them, and no rows is no value. */
    private static function cleanField(Field $field, mixed $value): mixed
    {
        if ('list' !== $field->type) {
            return $field->normalize($value);
        }

        return self::filledRows($field->normalize($value));
    }

    /** @return ?list<mixed> */
    private static function filledRows(mixed $rows): ?array
    {
        $filled = is_array($rows) ? array_values(array_filter($rows, self::filled(...))) : [];

        return [] === $filled ? null : $filled;
    }

    /**
     * @param array<string, Field> $fields
     * @param array<array-key, mixed> $value
     *
     * @return ?array<string, mixed>
     */
    private static function cleanKeyed(array $fields, array $value): ?array
    {
        $clean = [];

        foreach ($fields as $key => $field) {
            $clean[$key] = $field->normalize($value[$key] ?? null);
        }

        $filled = self::filled($clean);

        return $filled ? $clean : null;
    }

    /** @param array<array-key, mixed> $values */
    private static function filled(array $values): bool
    {
        return [] !== array_filter($values, static fn (mixed $v): bool => null !== $v && '' !== $v && false !== $v && [] !== $v);
    }

    /**
     * What the editor gets (state.blockTypes) when the type is edited with fields.
     *
     * @return array{label: string, fields: Field|array<string, Field>|null}
     */
    #[Override]
    public function jsonSerialize(): array
    {
        return ['label' => translate($this->label), 'fields' => $this->fields];
    }
}
