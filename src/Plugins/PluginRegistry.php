<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use Closure;
use Lapis\Content\BuiltInBlock;
use Lapis\Data\Table;
use Lapis\LapisConfig;
use Lapis\Settings\Field;
use Lapis\SiteCodeWasInvalid;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Tempest\Router\HttpMiddleware;

use function array_key_exists;
use function basename;
use function filemtime;
use function in_array;
use function md5;
use function preg_match;
use function substr;

/**
 * Everything the installed plugins added. Filled once per boot.
 *
 * One list per kind of contribution, as Extend has a method for each.
 * @mago-expect lint:too-many-properties
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods what plugins register: one add method per kind of extension.
final class PluginRegistry
{
    /** @var list<class-string<Plugin>> discovered plugin classes */
    private array $classes = [];

    /** @var array<string, Plugin> enabled plugins by name */
    private(set) array $plugins = [];

    /** @var array<string, Plugin> discovered but disabled in lapis.config.php */
    private(set) array $disabled = [];

    /** @var array<string, BlockType> */
    private(set) array $blockTypes = [];

    /** @var array<string, Field> */
    private(set) array $settings = [];

    /** The editor's own panels; a plugin panel cannot take these names. */
    public const array RESERVED_PANELS = ['page', 'pages', 'settings', 'changes', 'media', 'seo', 'submissions', 'data', 'users', 'log'];

    /** @var array<string, Panel> settings panels declared in PHP (Extend::panel) */
    private(set) array $panels = [];

    /** @var array<string, string> */
    private(set) array $pageTypes = [];

    /** @var list<array{0: ?string, 1: HttpMiddleware|Closure|string}> */
    private(set) array $middleware = [];

    /** @var array<string, array<string, string>> plugin name => [file name => absolute path] */
    private(set) array $editorScripts = [];

    /** @var array<string, array{table: \Lapis\Data\Table, plugin: string}> */
    private(set) array $tables = [];

    /** @var list<array{directory: string, prefix: string}> */
    private(set) array $pages = [];

    /** Whether boot() has registered the plugins. */
    private bool $booted = false;

    /** The container the plugins are made with. */
    public function __construct(
        private readonly Container $container,
    ) {}

    /** @param class-string<Plugin> $class */
    public function discovered(string $class): void
    {
        if (in_array($class, $this->classes, strict: true)) {
            return;
        }

        $this->classes[] = $class;
    }

    /** Makes and registers the plugins configured in lapis.config.php, once. */
    public function boot(LapisConfig $config): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        foreach ($this->classes as $class) {
            $plugin = $this->container->get($class);
            $name = $plugin->name();

            $matched = 1 === preg_match('/^[a-z0-9][a-z0-9-]*$/', $name);

            if (! $matched) {
                throw new SiteCodeWasInvalid("Invalid plugin name \"{$name}\" ({$class}): use lowercase letters, digits and dashes.");
            }

            if (array_key_exists($name, $this->plugins)) {
                throw new SiteCodeWasInvalid("Two plugins are called \"{$name}\": " . $this->plugins[$name]::class . " and {$class}.");
            }

            if (! ($config->plugins[$name] ?? true)) {
                $this->disabled[$name] = $plugin;

                continue;
            }

            $this->plugins[$name] = $plugin;
            $plugin->register(new Extend($this, $plugin));
        }
    }

    /** A setting of a plugin; a key taken twice is a bug. */
    public function addSetting(string $key, Field $field, Plugin $plugin): void
    {
        if (array_key_exists($key, $this->settings)) {
            throw new SiteCodeWasInvalid("Setting \"{$key}\" is registered twice (plugin {$plugin->name()}).");
        }

        $this->settings[$key] = $field;
    }

    /** A block type of a plugin; one taken by a built-in block or another plugin is a bug. */
    public function addBlockType(string $type, BlockType $definition, Plugin $plugin): void
    {
        $builtIn = BuiltInBlock::tryFrom($type);
        $taken = null !== $builtIn || array_key_exists($type, $this->blockTypes);

        if ($taken) {
            throw new SiteCodeWasInvalid("Block type \"{$type}\" already exists (plugin {$plugin->name()}).");
        }

        $this->blockTypes[$type] = $definition;
    }

    /** A settings panel declared with Extend::panel(). */
    public function addPanel(string $name, Panel $panel, Plugin $plugin): void
    {
        if (array_key_exists($name, $this->panels)) {
            throw new SiteCodeWasInvalid("Panel \"{$name}\" is registered twice (plugin {$plugin->name()}).");
        }

        $this->panels[$name] = $panel;
    }

    /** A page type the editor offers, with its label. */
    public function addPageType(string $type, string $label): void
    {
        $this->pageTypes[$type] = $label;
    }

    /** A middleware for every request, or for those under $path. */
    public function addMiddleware(HttpMiddleware|Closure|string $middleware, ?string $path): void
    {
        $this->middleware[] = [$path, $middleware];
    }

    /** A data table of a plugin; a name taken twice is a bug. */
    public function addTable(string $name, Table $table, Plugin $plugin): void
    {
        if (array_key_exists($name, $this->tables)) {
            throw new SiteCodeWasInvalid("Data table \"{$name}\" is registered twice (plugins {$this->tables[$name]['plugin']} and {$plugin->name()}).");
        }

        $this->tables[$name] = ['table' => $table, 'plugin' => $plugin->name()];
    }

    /** A folder of pages, served under $prefix. */
    public function addPages(string $directory, string $prefix): void
    {
        $this->pages[] = ['directory' => $directory, 'prefix' => $prefix];
    }

    /** A script the editor loads for the plugin. */
    public function addEditorScript(Plugin $plugin, string $file): void
    {
        $this->editorScripts[$plugin->name()][basename($file)] = $file;
    }

    /** A plugin's block type, null if none has this name. */
    public function blockType(string $type): ?BlockType
    {
        return $this->blockTypes[$type] ?? null;
    }

    /** The file of a plugin's editor script, null if it registered none by that name. */
    public function editorScript(string $plugin, string $file): ?string
    {
        return $this->editorScripts[$plugin][$file] ?? null;
    }

    /** @return list<string> URLs of all editor modules, versioned by file time */
    public function editorScriptUrls(string $prefix): array
    {
        $urls = [];

        foreach ($this->editorScripts as $plugin => $files) {
            foreach ($files as $name => $path) {
                $urls[] = "{$prefix}/plugins/{$plugin}/{$name}?v=" . substr(md5((string) filemtime($path)), offset: 0, length: 8);
            }
        }

        return $urls;
    }
}
