<?php

declare(strict_types=1);

namespace Lapis\Content;

use Lapis\Plugins\BlockType;
use Override;

/**
 * A plugin's BlockType as a BlockKind.
 *
 * @internal Not part of the frozen API (docs/api-review.md): plugins use BlockType, templates <x-block>.
 */
final readonly class PluginBlock implements BlockKind
{
    /** The type's name and the plugin's definition of it. */
    public function __construct(
        private string $name,
        private BlockType $definition,
    ) {}

    /** The type's name, as in <x-block type="…">. */
    #[Override]
    public function name(): string
    {
        return $this->name;
    }

    /** By the type's fields, then its sanitize callback (BlockType::clean()). */
    #[Override]
    public function clean(mixed $value): mixed
    {
        return $this->definition->clean($value);
    }

    /**
     * Whether the cleaned value has something to show: not null, '' or [].
     *
     * @mutation-free
     */
    #[Override]
    public function hasValue(mixed $value): bool
    {
        return null !== $value && '' !== $value && [] !== $value;
    }

    /** The plugin's render() of the cleaned value. */
    #[Override]
    public function html(mixed $value, array $attributes): string
    {
        return ($this->definition->render)($value, $attributes);
    }

    /** The definition's wrapper element. */
    #[Override]
    public function tag(): string
    {
        return $this->definition->tag;
    }
}
