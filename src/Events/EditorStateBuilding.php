<?php

declare(strict_types=1);

namespace Lapis\Events;

use function is_array;

/**
 * The editor's initial state is being built. A plugin hands data to its
 * editor scripts with plugin(): $event->plugin('opening-hours', ['week' => …]);
 * in the script: lapis.plugin('opening-hours').week. The rest of $state is
 * the editor's own and may change between versions.
 */
final class EditorStateBuilding
{
    /** @param array<string, mixed> $state */
    public function __construct(
        public array $state,
    ) {}

    /**
     * Adds data for the plugin's editor scripts (merged with what is there).
     *
     * @param array<string, mixed> $data
     */
    public function plugin(string $name, array $data): void
    {
        /** @var mixed $plugins */
        $plugins = $this->state['plugins'] ?? [];
        $plugins = is_array($plugins) ? $plugins : [];
        /** @var mixed $own */
        $own = $plugins[$name] ?? [];
        $plugins[$name] = [...(is_array($own) ? $own : []), ...$data];
        $this->state['plugins'] = $plugins;
    }
}
