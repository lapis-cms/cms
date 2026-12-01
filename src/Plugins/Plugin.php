<?php

declare(strict_types=1);

namespace Lapis\Plugins;

/**
 * A Lapis plugin is a composer package that requires lapis/cms and contains
 * a class implementing this interface. Lapis finds it by itself; there is
 * nothing to register. Disable one in lapis.config.php: plugins: ['name' => false].
 *
 *   final class OpeningHours implements Plugin
 *   {
 *       public function name(): string { return 'opening-hours'; }
 *       public function title(): string { return 'Opening hours'; }
 *
 *       public function register(Extend $lapis): void
 *       {
 *           $lapis->settings(['hours_note' => new Text('Note')]);
 *           $lapis->blockType('hours', new BlockType(render: …, sanitize: …, editor: 'hours.js'));
 *           $lapis->editorScript(__DIR__ . '/../resources/panel.js');
 *       }
 *   }
 *
 * View components (x-*.view.php), console commands and #[EventHandler]s in
 * the plugin package are discovered by Tempest as usual.
 *
 * @api
 */
interface Plugin
{
    /** Unique, URL-safe identifier (lowercase letters, digits, dashes). */
    public function name(): string;

    /** Human readable name, shown in the editor and in `./lapis plugins`. */
    public function title(): string;

    /** Adds the plugin's settings, block types, panels, tables, pages and the rest, with one call on $lapis each. */
    public function register(Extend $lapis): void;
}
