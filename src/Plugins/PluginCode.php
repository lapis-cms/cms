<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use Lapis\Settings\Field;
use Lapis\SiteCodeWasInvalid;

use function in_array;
use function is_dir;
use function is_file;
use function preg_match;
use function realpath;
use function str_ends_with;
use function trim;

/**
 * The checks of what a plugin registers: a mistake is a bug in the plugin's
 * code (SiteCodeWasInvalid), found when the plugin loads.
 *
 * @internal
 */
final class PluginCode
{
    /** A name of lowercase letters, digits and dashes, starting with a letter (a block type, a panel). */
    public static function slug(Plugin $plugin, string $what, string $name): void
    {
        $slug = preg_match('/^[a-z][a-z0-9-]*$/', $name);

        if (1 !== $slug) {
            throw new SiteCodeWasInvalid("Invalid {$what} name of plugin {$plugin->name()}: {$name}");
        }
    }

    /** A table name: a slug of at most 41 characters. */
    public static function tableName(Plugin $plugin, string $name): void
    {
        $valid = preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name);

        if (1 !== $valid) {
            throw new SiteCodeWasInvalid("Invalid table name of plugin {$plugin->name()}: {$name}");
        }
    }

    /**
     * A panel's name that is no editor panel, and the settings it edits.
     *
     * @param list<string> $settings
     */
    public static function panel(Plugin $plugin, string $name, array $settings): void
    {
        self::slug($plugin, 'panel', $name);

        if (in_array($name, PluginRegistry::RESERVED_PANELS, strict: true)) {
            throw new SiteCodeWasInvalid("Invalid panel name of plugin {$plugin->name()}: {$name}");
        }

        if ([] === $settings) {
            throw new SiteCodeWasInvalid("Panel {$name} of plugin {$plugin->name()} needs the keys of the settings it edits.");
        }
    }

    /** A setting that is a Field. */
    public static function field(Plugin $plugin, int|string $key, mixed $field): Field
    {
        if (! $field instanceof Field) {
            throw new SiteCodeWasInvalid("Setting {$key} of plugin {$plugin->name()} is not a " . Field::class);
        }

        return $field;
    }

    /**
     * The pages folder as an absolute path, and the prefix without its outer slashes.
     *
     * @return array{0: string, 1: string}
     */
    public static function pages(Plugin $plugin, string $directory, string $prefix): array
    {
        $isDir = is_dir($directory);

        if (! $isDir) {
            throw new SiteCodeWasInvalid("Pages folder of plugin {$plugin->name()} not found: {$directory}");
        }

        $prefix = trim($prefix, characters: '/');
        $valid = '' === $prefix || 1 === preg_match('#^[a-z0-9][a-z0-9_-]*(/[a-z0-9][a-z0-9_-]*)*$#', $prefix);

        if (! $valid) {
            throw new SiteCodeWasInvalid("Invalid page prefix of plugin {$plugin->name()}: {$prefix}");
        }

        $real = realpath($directory);

        return [false === $real ? $directory : $real, $prefix];
    }

    /** An editor script: a .js file that is there. */
    public static function script(Plugin $plugin, string $file): void
    {
        $script = is_file($file) && str_ends_with($file, '.js');

        if (! $script) {
            throw new SiteCodeWasInvalid("Editor script of plugin {$plugin->name()} not found: {$file}");
        }
    }
}
