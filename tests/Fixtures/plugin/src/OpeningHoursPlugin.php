<?php

declare(strict_types=1);

namespace Lapis\TestPlugin;

use Closure;
use Lapis\Data\Columns\Date;
use Lapis\Data\Columns\Text as TextColumn;
use Lapis\Data\Table;
use Lapis\Plugins\BlockType;
use Lapis\Plugins\Extend;
use Lapis\Plugins\Plugin;
use Lapis\Settings\Fields\Rows;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Time;
use Lapis\Settings\Fields\Toggle;
use Override;
use Tempest\Http\Request;

/**
 * Test fixture (lapis/opening-hours, plus pages). Use in a template:
 *
 *   <x-block type="hours" name="opening_hours" global>Coming soon…</x-block>
 */
final class OpeningHoursPlugin implements Plugin
{
    /** The plugin's name. */
    #[Override]
    public function name(): string
    {
        return 'opening-hours';
    }

    /** Its name in the editor. */
    #[Override]
    public function title(): string
    {
        return 'Opening hours';
    }

    /** Everything the plugin adds, with one call on $lapis each. */
    #[Override]
    public function register(Extend $lapis): void
    {
        $lapis->settings([
            'hours_note' => new Text('opening_hours.note_label', default: 'Closed on public holidays.'),
        ]);

        $lapis->blockType('hours', new BlockType(
            render: Hours::render(...),
            sanitize: Hours::sanitize(...),
            editor: __DIR__ . '/../resources/hours.js',
            tag: 'div',
            label: 'opening_hours.title',
        ));

        // Tells caches and debugging tools that the plugin ran.
        $lapis->middleware(static fn (Request $request, Closure $next) => $next($request)->addHeader('X-Lapis-Plugin', 'opening-hours'));

        $lapis->editorScript(__DIR__ . '/../resources/panel.js');

        // The same, declared in PHP: a block type edited with fields, a settings panel.
        $lapis->blockType('schedule', new BlockType(
            label: 'Schedule',
            fields: new Rows('Schedule', fields: [
                'event' => new Text('Event'),
                'at' => new Time('At'),
                'live' => new Toggle('Live'),
            ]),
            render: Schedule::render(...),
        ));
        $lapis->panel('hours-note', 'Hours note', settings: ['hours_note']);

        // Own data (edited in the editor's data panel) and pages under /opening-hours.
        $lapis->table('closed-days', new Table(
            label: 'opening_hours.closed_days',
            columns: [
                'day' => new Date('opening_hours.day', required: true, index: true),
                'reason' => new TextColumn('opening_hours.reason', help: 'opening_hours.reason_help'),
            ],
        ));

        $lapis->pages(__DIR__ . '/../pages', prefix: 'opening-hours');
    }
}
