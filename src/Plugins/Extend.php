<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use Closure;
use Lapis\Data\Table;
use Lapis\Settings\Field;
use Tempest\Router\HttpMiddleware;

use function array_values;

/**
 * What a plugin can add to Lapis. Handed to Plugin::register().
 */
final readonly class Extend
{
    /** The registry the plugin adds to, and the plugin. */
    public function __construct(
        private PluginRegistry $registry,
        public Plugin $plugin,
    ) {}

    /**
     * Global settings, shown in the editor's settings panel in a group named
     * after the plugin (unless the field has its own group). Prefix your keys.
     *
     * @param array<string, Field> $fields
     */
    public function settings(array $fields, ?string $group = null): self
    {
        // Checked: the plugin's code, not typed by anything.
        /** @var mixed $field */
        foreach ($fields as $key => $field) {
            $field = PluginCode::field($this->plugin, $key, $field);

            if (Field::GENERAL === $field->group || null !== $group) {
                $field = $field->inGroup($group ?? $this->plugin->title());
            }

            $this->registry->addSetting($key, $field, $this->plugin);
        }

        return $this;
    }

    /**
     * A new block type for <x-block type="$type">.
     */
    public function blockType(string $type, BlockType $definition): self
    {
        PluginCode::slug($this->plugin, 'block type', $type);
        $this->registry->addBlockType($type, $definition, $this->plugin);

        if (null !== $definition->editor) {
            $this->editorScript($definition->editor);
        }

        return $this;
    }

    /**
     * A toolbar panel (in "More") that edits some global settings: the
     * plugin's own or the site's, by key. No JavaScript needed; for a panel of
     * your own, register one in an editor module (lapis.registerPanel). Shown
     * to those who may change settings (admins).
     *
     *   $lapis->panel('opening-hours', 'Opening hours', settings: ['hours_note']);
     *
     * @param list<string> $settings
     */
    public function panel(string $name, string $label, array $settings, ?string $title = null): self
    {
        PluginCode::panel($this->plugin, $name, $settings);
        $this->registry->addPanel($name, new Panel($name, $label, array_values($settings), $title), $this->plugin);

        return $this;
    }

    /** A page type, offered when creating a page. */
    public function pageType(string $type, string $label): self
    {
        $this->registry->addPageType($type, $label);

        return $this;
    }

    /**
     * Page middleware for every page (or the paths matching $path, like the
     * keys in _middleware.php). Runs before the site's own _middleware.php files.
     */
    public function middleware(HttpMiddleware|Closure|string $middleware, ?string $path = null): self
    {
        $this->registry->addMiddleware($middleware, $path);

        return $this;
    }

    /**
     * A data table (like a data/{name}.php file of the site): created and
     * migrated on its own, edited in the editor's data panel, queried with
     * $cms->data($name). A site file with the same name replaces it.
     */
    public function table(string $name, Table $table): self
    {
        PluginCode::tableName($this->plugin, $name);
        $this->registry->addTable($name, $table, $this->plugin);

        return $this;
    }

    /**
     * A folder routed like the site's pages/ folder, optionally under a path
     * prefix ('events' → /events/…). The site's own files win when both
     * have the same route.
     */
    public function pages(string $directory, string $prefix = ''): self
    {
        [$directory, $prefix] = PluginCode::pages($this->plugin, $directory, $prefix);
        $this->registry->addPages($directory, $prefix);

        return $this;
    }

    /**
     * An ES module loaded by the editor (signed-in editors only). It gets the
     * editor API as its default export's argument:
     *
     *   export default function (lapis) {
     *       lapis.registerPanel('hours', { label: 'Opening hours', render(body) { … } });
     *   }
     */
    public function editorScript(string $file): self
    {
        PluginCode::script($this->plugin, $file);
        $this->registry->addEditorScript($this->plugin, $file);

        return $this;
    }
}
