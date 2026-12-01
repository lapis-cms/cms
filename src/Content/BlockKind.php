<?php

declare(strict_types=1);

namespace Lapis\Content;

/**
 * What a block type is: how its stored value is cleaned, when it counts as
 * filled, and its inner HTML. Built-in types (BuiltInBlock) and plugin types
 * (PluginBlock) have the same shape; BlockTypes finds them by name.
 *
 * clean() is the only cleaning: it runs on save, on revisions and on display,
 * because a stored value may have been saved under another type, come from a
 * revision or from a restored backup.
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
interface BlockKind
{
    /** The type's name, as in <x-block type="…"> and the blocks table. */
    public function name(): string;

    /** The value as stored and rendered: what is not allowed (script, a javascript: link) removed. */
    public function clean(mixed $value): mixed;

    /**
     * Whether a cleaned value has something to show (else the template's default).
     *
     * @mutation-free
     */
    public function hasValue(mixed $value): bool;

    /**
     * Inner HTML of a cleaned, filled value; escaped.
     *
     * @param array<string, mixed> $attributes the template's attributes
     */
    public function html(mixed $value, array $attributes): string;

    /** The wrapper element when the template names none. */
    public function tag(): string;
}
