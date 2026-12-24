<?php

declare(strict_types=1);

use Lapis\Content\BlockRepository;
use Lapis\Data\DataRegistry;
use Lapis\Database\Db;
use Lapis\Events\BlocksPublished;
use Lapis\Events\EditorStateBuilding;
use Lapis\LapisConfig;
use Lapis\Plugins\BlockType;
use Lapis\Plugins\Extend;
use Lapis\Plugins\PluginRegistry;
use Lapis\Settings\Fields\Rows;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Time;
use Lapis\Settings\Fields\Toggle;
use Lapis\SiteCodeWasInvalid;
use Lapis\TestPlugin\OpeningHoursPlugin;
use Lapis\View\Cms;
use Tempest\Http\Status;

/*
 * The fixture plugin (tests/Fixtures/plugin, a copy of lapis/opening-hours) is a composer package,
 * installed as a dev dependency exactly like a site would install a plugin.
 */

it('discovers plugins installed with composer', function () {
    $registry = $this->container->get(PluginRegistry::class);

    expect($registry->plugins)
        ->toHaveKey('opening-hours')
        ->and($registry->plugins['opening-hours'])
        ->toBeInstanceOf(OpeningHoursPlugin::class)
        ->and($registry->blockTypes)
        ->toHaveKey('hours');
});

it('lists plugins on the console', function () {
    $this->console
        ->call('plugins')
        ->assertSuccess()
        ->assertContains('opening-hours')
        ->assertContains('lapis/test-plugin')
        ->assertContains('hours');
});

it('can be switched off in lapis.config.php', function () {
    $registry = new PluginRegistry($this->container);
    $registry->discovered(OpeningHoursPlugin::class);
    $registry->boot(new LapisConfig(plugins: ['opening-hours' => false]));

    expect($registry->plugins)
        ->toBeEmpty()
        ->and($registry->disabled)
        ->toHaveKey('opening-hours')
        ->and($registry->blockTypes)
        ->toBeEmpty();
});

it('shows the default content of a plugin block until edited', function () {
    $this->assertSeeText($this->visit('/opening-hours')->assertOk(), 'Opening hours coming soon.');
});

it('renders a cleaned global default and starts the custom editor there without a draft', function () {
    $cms = $this->container->get(Cms::class);
    $repository = $this->container->get(BlockRepository::class);
    $hours = fn () => $cms->blockView('opening_hours', 'hours', true, ['default' => [['days' => '<b>Friday</b>', 'open' => '8:00', 'close' => '16:00']]]);
    $view = $hours();

    expect($view->showDefault())
        ->toBeFalse()
        ->and($view->html())
        ->toContain('Friday', '08:00–16:00')
        ->not->toContain('<b>')->and($view->open())
        ->not->toContain('data-lapis-value', 'Friday');

    $this->actingAsEditor()->withEditMode();
    $view = $hours();
    expect(html_entity_decode($view->open()))
        ->toContain('data-lapis-value="[{"days":"Friday","open":"08:00","close":"16:00"}]"')
        ->and($view->hasValue())
        ->toBeFalse()
        ->and($view->hasDraft)
        ->toBeFalse()
        ->and($repository->value('global', 'opening_hours', draft: true))
        ->toBeNull();

    $repository->saveDraft('global', 'opening_hours', 'hours', [['days' => 'Sunday', 'closed' => true]]);
    expect($hours()->html())->toContain('Sunday')->not->toContain('Friday');
    $repository->discard();
    expect($hours()->html())->toContain('Friday');
});

it('fills the fields panel with the cleaned rows used for rendering', function () {
    $this->actingAsEditor()->withEditMode();
    $view = $this->container->get(Cms::class)->blockView('events', 'schedule', false, [
        'default' => [['event' => ' Opening ', 'at' => '9:05', 'live' => 'yes']],
    ]);

    expect($view->html())
        ->toContain('09:05 Opening (live)')
        ->and(html_entity_decode($view->open()))
        ->toContain('data-lapis-value="[{"event":"Opening","at":"09:05","live":true}]"');
});

it('uses the slot when a plugin rejects a default or is missing', function () {
    $cms = $this->container->get(Cms::class);

    foreach ([['hours', 'invalid'], ['missing', 'private'], ['missing', ['address' => 'private']]] as [$type, $default]) {
        $view = $cms->blockView('place', $type, false, ['default' => $default]);
        expect($view->showDefault())
            ->toBeTrue()
            ->and($view->defaultText())
            ->toBeNull()
            ->and($view->open())
            ->not->toContain('private', 'Array');
    }
});

it('renders a plugin block from its stored value', function () {
    $repository = $this->container->get(BlockRepository::class);
    $repository->saveDraft('global', 'opening_hours', 'hours', [['days' => 'Monday–Friday', 'open' => '08:00', 'close' => '16:00'], ['days' => 'Sunday', 'closed' => true]]);
    $repository->publish();

    $response = $this->visit('/opening-hours');

    $this
        ->assertSeeText($response, 'Monday–Friday')
        ->assertSeeText($response, '08:00–16:00')
        ->assertSeeText($response, 'closed')
        ->assertDontSeeText($response, 'coming soon');
});

it('sanitizes plugin block values with the plugin sanitizer', function () {
    $this->actingAsEditor();

    $response = $this
        ->api()
        ->saveBlock(
            'global',
            'opening_hours',
            [
                ['days' => '<script>alert(1)</script>Monday', 'open' => '8:00', 'close' => '16:00'],
                ['days' => 'Tuesday', 'open' => '25:00', 'close' => '16:00'], // invalid time: dropped
                'junk',
            ],
            'hours',
        )
        ->assertOk();

    $this->assertDraft('global', 'opening_hours', [['days' => 'alert(1)Monday', 'open' => '08:00', 'close' => '16:00']]);

    // The editor gets the server-rendered HTML back.
    expect($response->body['html'])->toContain('<table class="opening-hours">')->not->toContain('<script>');
});

it('adds its setting to the settings panel in its own group', function () {
    $this->actingAsEditor();

    $state = $this->editorState('/');

    expect($state['settings']['fields']['hours_note']['group'])
        ->toBe('Opening hours')
        ->and($state['plugins'])
        ->toHaveKey('opening-hours')
        ->and($state['editorScripts'])
        ->toHaveCount(2);

    $this->api()->saveSettings(['hours_note' => 'Vacation in August.'])->assertOk();
    $this->asGuest();
    $this->assertSeeText($this->visit('/opening-hours'), 'Vacation in August.');
});

it('serves only the registered editor modules', function () {
    $this->actingAsEditor();
    $url = $this->editorState('/')['editorScripts'][0];

    // @mago-expect lint:no-literal-password strtok's separator parameter is called token; '?' is no secret.
    $this->assertHeaderContains($this->http->get(strtok($url, token: '?'))->assertOk(), 'Content-Type', 'javascript');
    $this->http->get('/_lapis/plugins/opening-hours/Hours.php')->assertNotFound();
    $this->http->get('/_lapis/plugins/opening-hours/..%2Fsrc%2FHours.php')->assertNotFound();
    $this->http->get('/_lapis/plugins/nincs/hours.js')->assertNotFound();
});

it('runs plugin middleware on every page', function () {
    $this->assertHeaderContains($this->visit('/contact'), 'X-Lapis-Plugin', 'opening-hours');
});

it('handles events: JSON-LD once opening hours are published', function () {
    expect((string) $this->visit('/contact')->body)->not->toContain('OpeningHoursSpecification');

    $this->actingAsEditor();
    $this->api()->saveBlock('global', 'opening_hours', [['days' => 'Monday', 'open' => '09:00', 'close' => '17:00']], 'hours');
    $this->api()->publish();
    $this->asGuest();

    $html = (string) $this->visit('/contact')->body;
    expect($html)->toContain('OpeningHoursSpecification')->toContain('"opens":"09:00"');
});

it('dispatches Lapis events', function () {
    $this->eventBus->preventEventHandling();
    $this->actingAsEditor();

    $this->api()->saveBlock('global', 'footer_note', 'New');
    $this->api()->publish();

    $this->eventBus->assertDispatched(BlocksPublished::class, fn (BlocksPublished $e) => 1 === $e->count && ['global'] === $e->scopes);
});

it('rejects unknown block types', function () {
    $this->actingAsEditor();

    $this->api()->saveBlock('global', 'x', 'y', 'no-such-type')->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('offers test helpers for plugin authors', function () {
    $this->assertPluginLoaded('opening-hours');

    expect($this->renderBlock('hours', [['days' => 'Saturday', 'closed' => true]]))
        ->toBe('<div><table class="opening-hours"><tbody><tr><th scope="row">Saturday</th><td>closed</td></tr></tbody></table></div>');
});

it('adds the plugin\'s own data table', function () {
    expect($this->container->get(DataRegistry::class)->get('closed-days'))
        ->not
        ->toBeNull()
        ->and($this->container->get(Db::class)->columns('data_closed_days'))
        ->toContain('day', 'reason');

    $this->actingAsEditor();
    expect(array_column($this->http->get('/_lapis/api/data')->assertOk()->body['items'], 'name'))->toContain('closed-days');
});

it('routes the plugin\'s pages under its prefix, and the site\'s own file wins', function () {
    $this->table('closed-days')->create(['day' => '2099-12-24', 'reason' => 'Christmas Eve']);

    $this->table('closed-days')->create(['day' => '2000-01-01', 'reason' => 'Old']);

    expect($this->http->get('/opening-hours/closed.json')->assertOk()->body)->toBe(['items' => [['day' => '2099-12-24', 'reason' => 'Christmas Eve']]]);

    // pages/opening-hours.php of the fixture site replaces the plugin's index.php.
    $this->visit('/opening-hours')->assertOk()->assertSee('hours-note');
});

it('hands plugin data to the editor scripts through EditorStateBuilding::plugin()', function () {
    $event = new EditorStateBuilding(['plugins' => ['opening-hours' => ['title' => 'Opening hours']]]);
    $event->plugin('opening-hours', ['week' => 'mon-fri']);
    $event->plugin('other', ['x' => 1]);

    expect($event->state['plugins'])->toBe([
        'opening-hours' => ['title' => 'Opening hours', 'week' => 'mon-fri'],
        'other' => ['x' => 1],
    ]);
});

// Editing declared in PHP: block types with fields, settings panels (no JavaScript).

it('sends block types with fields and PHP panels to the editor', function () {
    $this->actingAsEditor();
    $state = $this->editorState('/');

    expect($state['blockTypes'])
        ->toHaveKey('schedule')
        ->not
        ->toHaveKey('hours')
        ->and($state['blockTypes']['schedule']['label'])
        ->toBe('Schedule')
        ->and($state['blockTypes']['schedule']['fields']['type'])
        ->toBe('list')
        ->and($state['blockTypes']['schedule']['fields']['fields']['at']['type'])
        ->toBe('time')
        ->and($state['panels'])
        ->toBe([['name' => 'hours-note', 'label' => 'Hours note', 'title' => 'Hours note', 'settings' => ['hours_note']]]);
});

it('cleans a fields block by its field types', function () {
    $this->actingAsEditor();

    $this
        ->api()
        ->saveBlock(
            'global',
            'schedule',
            [
                ['event' => ' Opening ', 'at' => '9:05', 'live' => 'yes'],
                ['event' => 'Late', 'at' => '25:00', 'live' => false], // not a time: dropped from the row
                ['event' => '', 'at' => '', 'live' => false], // an empty row from the editor
            ],
            'schedule',
        )
        ->assertOk();

    $this->assertDraft(
        'global',
        'schedule',
        [
            ['event' => 'Opening', 'at' => '09:05', 'live' => true],
            ['event' => 'Late', 'at' => null, 'live' => false],
        ],
    );
    $this->assertSeeText($this->visit('/opening-hours'), '09:05 Opening (live)');
});

it('cleans keyed fields, then runs the sanitizer', function () {
    $type = new BlockType(
        render: static fn () => '',
        sanitize: static fn (?array $value) => null === $value ? null : [...$value, 'checked' => true],
        fields: ['title' => new Text('Title'), 'urgent' => new Toggle('Urgent'), 'at' => new Time('At')],
    );

    expect($type->clean(['title' => ' Hi ', 'at' => '7:30', 'extra' => 'dropped']))
        ->toBe(['title' => 'Hi', 'urgent' => false, 'at' => '07:30', 'checked' => true])
        ->and($type->clean(['title' => '', 'urgent' => false]))
        ->toBeNull()
        ->and(new BlockType(render: static fn () => '', fields: new Rows('Rows', fields: ['a' => new Text('A')]))->clean([['a' => '']]))
        ->toBeNull()
        ->and(new BlockType(render: static fn () => '')->clean('as is'))
        ->toBe('as is');
});

it('checks the panels a plugin declares', function () {
    $registry = new PluginRegistry($this->container);
    $extend = new Extend($registry, $this->container->get(OpeningHoursPlugin::class));

    $extend->panel('notes', 'Notes', settings: ['hours_note']);

    expect(fn () => $extend->panel('settings', 'Mine', settings: ['x']))
        ->toThrow(SiteCodeWasInvalid::class)
        ->and(fn () => $extend->panel('Bad Name', 'Mine', settings: ['x']))
        ->toThrow(SiteCodeWasInvalid::class)
        ->and(fn () => $extend->panel('empty', 'Empty', settings: []))
        ->toThrow(SiteCodeWasInvalid::class)
        ->and(fn () => $extend->panel('notes', 'Again', settings: ['x']))
        ->toThrow(SiteCodeWasInvalid::class);
});
