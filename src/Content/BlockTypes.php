<?php

declare(strict_types=1);

namespace Lapis\Content;

use Lapis\Plugins\PluginRegistry;

/**
 * Every block type by name: the built-in ones and those plugins add.
 *
 *   $kind = $types->get('richtext');   // null for an unknown type
 *   $kind->clean($value);              // on save, revisions and display alike
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
final readonly class BlockTypes
{
    /** The plugins, whose block types come after the built-in ones. */
    public function __construct(
        private PluginRegistry $plugins,
    ) {}

    /** A type blocks can be saved under, or null when there is none by that name. */
    public function get(string $type): ?BlockKind
    {
        $builtIn = BuiltInBlock::tryFrom($type);

        if (null !== $builtIn) {
            return $builtIn;
        }

        $definition = $this->plugins->blockType($type);

        return null === $definition ? null : new PluginBlock($type, $definition);
    }

    /** What <x-block type="…"> renders as: unknown types (and the lists, <x-repeat> and <x-sections>) as text. */
    public function forTemplate(string $type): BlockKind
    {
        $kind = $this->get($type);

        return null === $kind || BuiltInBlock::Repeat === $kind || BuiltInBlock::Sections === $kind ? BuiltInBlock::Text : $kind;
    }
}
