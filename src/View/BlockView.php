<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Content\BlockKind;
use Lapis\Content\BuiltInBlock;
use Lapis\Content\PluginBlock;
use Lapis\Support\Html;

use function is_array;
use function is_scalar;
use function preg_match;
use function preg_replace;
use function strtolower;
use function trim;

/**
 * Renders one editable block. Used by the `<x-block>` component.
 *
 *   <x-block name="title" tag="h1">Default title</x-block>
 *   <x-block name="body" type="richtext"><p>Default text</p></x-block>
 *   <x-block name="hero" type="image" src="/assets/images/hero.jpg" alt="…" />
 *   <x-block name="cta" type="link" href="/contact">Write to us</x-block>
 *   <x-block name="footer" global>…</x-block>
 *
 * The value comes cleaned by its type (BlockKind::clean(), see Cms::blockView()).
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
// @mago-expect lint:cyclomatic-complexity the view of one block, as <x-block> uses it; its attributes are in BlockAttributes.
// @mago-expect lint:too-many-methods the view of one block, as <x-block> uses it; its attributes are in BlockAttributes.
final readonly class BlockView
{
    /** The block's type name: text, richtext, image, link or a plugin's. */
    public string $type;

    /** The editor and renderer share the cleaned fallback without marking it as stored. */
    public mixed $displayValue;

    // @mago-expect lint:excessive-parameter-list a view of one block: every value its template tag needs, made in one place (Cms::blockView()).
    /** The block's name, type, scope, cleaned value, whether the page is being edited and has a draft of it, the template's attributes, an image's variant, and the stored version (the editor sends it back on save). */
    public function __construct(
        public string $name,
        public BlockKind $kind,
        public string $scope,
        /** Cleaned by $kind. */
        public mixed $value,
        public bool $editing,
        public bool $hasDraft,
        /** @var array<string, mixed> */
        public array $attributes,
        /** @var array{src: string, srcset: ?string, width: int, height: int}|null image variant for this place */
        public ?array $sources = null,
        public int $version = 0,
    ) {
        $this->type = $kind->name();
        $this->displayValue =
            $kind instanceof PluginBlock && ! $this->hasValue() && null !== ($attributes['default'] ?? null)
                ? $kind->clean($attributes['default'])
                : $value;
    }

    /**
     * Whether the block has a stored value to show (else the template's default).
     *
     * @mutation-free
     */
    public function hasValue(): bool
    {
        return $this->kind->hasValue($this->value);
    }

    /** The element: the template's tag="…" if it is a valid name, else the type's. */
    public function tag(): string
    {
        $tag = strtolower($this->attribute('tag') ?? $this->kind->tag());
        $valid = preg_match('/^[a-z][a-z0-9-]*$/', $tag);

        return 1 === $valid ? $tag : 'div';
    }

    /** The opening tag, with its attributes; an image is its whole <img> ('' without a src). */
    public function open(): string
    {
        $attributes = BlockAttributes::of($this);
        // The value is cleaned by its type: for an image and a link an array of strings.
        $value = $this->hasValue() && is_array($this->value) ? $this->value : null;

        if (BuiltInBlock::Image === $this->kind) {
            $attributes = BlockAttributes::image($this, $attributes, $value);

            return '' === ($attributes['src'] ?? '') ? '' : '<img' . Html::attributes($attributes) . '>';
        }

        if (BuiltInBlock::Link === $this->kind) {
            $attributes = BlockAttributes::link($this, $attributes, $value);
        }

        return "<{$this->tag()}" . Html::attributes($attributes) . '>';
    }

    /** The rendered value, including a plugin's cleaned default. */
    public function html(): string
    {
        return $this->kind->hasValue($this->displayValue) ? $this->kind->html($this->displayValue, $this->attributes) : '';
    }

    /** The closing tag ('' for an image). */
    public function close(): string
    {
        return BuiltInBlock::Image === $this->kind ? '' : "</{$this->tag()}>";
    }

    /**
     * Default (slot) content comes from the template with its indentation and
     * line breaks; editable plain text would show those, so it is tidied.
     */
    public function tidyDefault(string $html): string
    {
        $html = trim($html);
        $plain = BuiltInBlock::Text === $this->kind || BuiltInBlock::Link === $this->kind;

        if (! $plain) {
            return $html;
        }

        return (string) (
            $this->has('multiline')
                ? preg_replace('/[ \t]*\R[ \t]*/', replacement: "\n", subject: $html)
                : preg_replace('/\s+/u', replacement: ' ', subject: $html)
        );
    }

    /**
     * The slot as the template has it, when nothing in it needs compiling (null when something does, or it is empty).
     * Tempest puts a line break between the parts of a compiled slot: `<a>link</a>.` would show a space before the full stop.
     * shortcut: a slot with an expression or a component in it keeps those line breaks, until Tempest stops adding them.
     *
     * @pure
     */
    public function staticDefault(string $source): ?string
    {
        $dynamic = preg_match('/<\?|\{\{|\{!!|<\/?x-|[\s"\'\/]:\S|\sas=/i', $source);

        return 0 === $dynamic && '' !== trim($source) ? $source : null;
    }

    /** Plain default text (`:default` or a repeat item's data), shown instead of the slot. */
    public function defaultText(): ?string
    {
        return $this->kind instanceof PluginBlock ? null : $this->attribute('default');
    }

    /**
     * Whether the template's default content shows: no value, and not an image (an image block always renders its <img>).
     *
     * @mutation-free
     */
    public function showDefault(): bool
    {
        return ! $this->kind->hasValue($this->displayValue) && 'image' !== $this->type;
    }

    /**
     * Whether the template gave the attribute (and not null).
     *
     * @mutation-free
     */
    public function has(string $key): bool
    {
        return null !== ($this->attributes[$key] ?? null);
    }

    /** A scalar attribute of the template as a string, or null. */
    public function attribute(string $key): ?string
    {
        /** @var mixed $value */
        $value = $this->attributes[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }
}
