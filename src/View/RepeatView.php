<?php

declare(strict_types=1);

namespace Lapis\View;

use Closure;
use Lapis\Support\Html;
use Lapis\Support\Value;

use function array_filter;
use function in_array;
use function is_array;
use function is_scalar;
use function json_encode;
use function preg_match;
use function strtolower;
use function trim;

use const ARRAY_FILTER_USE_BOTH;

/**
 * A repeatable list on a page: <x-repeat name="prices" tag="ul" item-tag="li" :items="$defaults">.
 *
 * Its own block (type "repeat") stores the order of the item ids; each item's
 * fields are ordinary blocks named "{name}.{id}.{field}" in the same scope.
 * Default items (from :items) get the ids d0, d1, … and show their data until edited.
 */
// @mago-expect lint:cyclomatic-complexity the view of one list, as <x-repeat> uses it.
final readonly class RepeatView
{
    /** The id of the hidden template item the editor copies for a new item. */
    public const string TEMPLATE_ID = '__new__';

    // @mago-expect lint:excessive-parameter-list a view of one list: every value its template tag needs, made in one place (Cms::repeatView()).
    /** The list's name and scope, its item ids, the default items' data, whether the page is edited and has a draft of the order, and the template's attributes. */
    public function __construct(
        public string $name,
        public string $scope,
        /** @var list<string> */
        public array $ids,
        /** @var array<string, array<string, mixed>> default data per default id */
        public array $defaults,
        public bool $editing,
        public bool $hasDraft,
        /** @var array<string, mixed> */
        public array $attributes,
    ) {}

    /** @return array<string, mixed> the data an item's fields fall back to */
    public function data(string $id): array
    {
        return $this->defaults[$id] ?? [];
    }

    /** The list's opening tag, with what the editor needs while editing. */
    public function open(): string
    {
        $attributes = array_filter(
            $this->attributes,
            static fn (mixed $v, string $k): bool => (
                ! in_array($k, ['name', 'items', 'tag', 'item-tag', 'item-class', 'item-attributes', 'global', 'help'], strict: true)
                && (is_scalar($v) || null === $v)
            ),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($this->editing) {
            $attributes += [
                'data-lapis-repeat' => $this->name,
                'data-lapis-scope' => $this->scope,
                'data-lapis-ids' => json_encode($this->ids),
                'data-lapis-help' => is_scalar($this->attributes['help'] ?? null) ? (string) $this->attributes['help'] : null,
            ];

            $attributes['data-lapis-draft'] = $this->hasDraft;
        }

        return '<' . $this->tag() . Html::attributes($attributes) . '>';
    }

    /** The list's closing tag. */
    public function close(): string
    {
        return "</{$this->tag()}>";
    }

    /**
     * `:item-attributes="fn (array $data, int $index) => ['style' => '--c:' . ($data['color'] ?? '#ccc')]"`
     * gives each item its own attributes (new items have no data).
     */
    public function itemOpen(string $id, int $index = 0): string
    {
        /** @var mixed $callback */
        $callback = $this->attributes['item-attributes'] ?? null;
        /** @var mixed $given */
        $given = $callback instanceof Closure ? $callback($this->data($id), $index) : [];
        $extra = is_array($given) ? $given : [];
        $class = trim(Value::text($this->attributes['item-class'] ?? '') . ' ' . Value::text($extra['class'] ?? ''));

        $attributes = array_filter(
            [
                ...$extra,
                'class' => '' === $class ? null : $class,
                'data-lapis-item' => $this->editing ? $id : null,
            ],
            static fn (mixed $v): bool => is_scalar($v),
        );

        return '<' . $this->itemTag() . Html::attributes($attributes) . '>';
    }

    /** An item's closing tag. */
    public function itemClose(): string
    {
        return "</{$this->itemTag()}>";
    }

    /** The list's element: tag="…" if it is a valid name, else div. */
    public function tag(): string
    {
        return self::safeTag((string) ($this->attributes['tag'] ?? 'div'));
    }

    /** An item's element: item-tag="…" if it is a valid name, else div. */
    public function itemTag(): string
    {
        return self::safeTag((string) ($this->attributes['item-tag'] ?? 'div'));
    }

    /** A tag name of letters, digits and dashes, else div. */
    public static function safeTag(string $tag): string
    {
        $tag = strtolower($tag);
        $valid = preg_match('/^[a-z][a-z0-9-]*$/', $tag);

        return 1 === $valid ? $tag : 'div';
    }
}
