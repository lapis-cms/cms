<?php

declare(strict_types=1);

/*
 * Lapis works around a few Tempest behaviours. These tests pin them down,
 * so a Tempest upgrade that changes them fails here first.
 * Documentation: docs/tempest-workarounds.md
 */

use Lapis\Console\RepairingScheduler;
use Lapis\Console\SiteCommands;
use Lapis\Database\Db;
use Lapis\Kernel\Configuration;
use Lapis\Paths;
use Lapis\View\CompiledViews;
use Tempest\Console\Input\ConsoleArgumentBag;
use Tempest\Console\Scheduler;
use Tempest\Console\Scheduler\GenericScheduler;
use Tempest\Console\Scheduler\SchedulerConfig;
use Tempest\Http\Session\Session;
use Tempest\Http\Session\SessionManager;
use Tempest\Http\Status;
use Tempest\HttpClient\Driver\Psr18Driver;
use Tempest\HttpClient\GenericHttpClient;
use Tempest\HttpClient\Testing\MockClient;
use Tempest\Process\ProcessExecutor;
use Tempest\View\ViewComponent;
use Tempest\View\ViewConfig;

use function Lapis\setting;
use function Tempest\internal_storage_path;
use function Tempest\Support\box;
use function Tempest\Support\Filesystem\delete;
use function Tempest\Support\Filesystem\write_file;

it('saves nested settings arrays (Request::get() returns ImmutableArray)', function () {
    $this->actingAsEditor();

    $menu = [['label' => 'Blog', 'url' => '/blog'], ['label' => 'Contact', 'url' => '/contact']];
    $this->api()->saveSettings(['menu' => $menu])->assertOk();

    expect(setting('menu'))->toBe($menu);
});

it('rolls back and rethrows inside Db::transaction (withinTransaction swallows errors)', function () {
    $db = $this->container->get(Db::class);

    try {
        $db->transaction(function () use ($db) {
            $db->run("INSERT INTO settings (\"key\", value, updated_at) VALUES ('x', '1', 'now')");

            throw new RuntimeException('failure');
        });
        $this->fail('The exception was swallowed');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('failure');
    }

    expect($db->value("SELECT COUNT(*) FROM settings WHERE \"key\" = 'x'"))->toBe(0);
});

it('renders its own 404 page and JSON errors (Tempest turns 4xx into exceptions)', function () {
    $this->assertSeeText($this->visit('/missing')->assertNotFound(), 'No such page');

    $response = $this->http->get('/_lapis/api/pending')->assertStatus(Status::UNAUTHORIZED);
    expect($response->body)->toBe(['ok' => false, 'error' => 'Please sign in.']);
});

it('passes loop variables to blocks through :default (nested :foreach scope)', function () {
    $response = $this->visit('/list')->assertOk();

    $this->assertSeeText($response, 'First item')->assertSeeText($response, 'Second item');
});

it('renders its own x-form on an installed site (Tempest has one too, and the first vendor component wins)', function () {
    // As on a site with lapis/cms in vendor/: here the package is the project itself, so its component already won.
    $views = $this->container->get(ViewConfig::class);
    $tempest = dirname(new ReflectionClass(ViewConfig::class)->getFileName()) . '/Components/x-form.view.php';
    $views->viewComponents['x-form'] = ViewComponent::fromPath($tempest);

    Configuration::apply($this->container, $this->paths);

    $this->visit('/form-page')->assertOk()->assertSee('id="form-contact"');
});

it('keeps an x-form of the site over its own', function () {
    $views = $this->container->get(ViewConfig::class);
    $own = new ViewComponent('x-form', '<p>Own form</p>', $this->paths->components('x-form.view.php'), isVendorComponent: false);
    $views->viewComponents['x-form'] = $own;

    Configuration::apply($this->container, $this->paths);

    expect($views->viewComponents['x-form'])->toBe($own);
});

afterEach(fn () => delete(GenericScheduler::getCachePath()));

it('runs the due tasks again after the scheduler\'s file was cut short (Tempest stops on it every time)', function (string $damaged) {
    $file = GenericScheduler::getCachePath();
    write_file($file, $damaged);
    $this->container->config(new SchedulerConfig()); // no task runs for real

    // When this stops throwing, RepairingScheduler can go.
    $tempest = new GenericScheduler($this->container->get(SchedulerConfig::class), $this->container->get(ConsoleArgumentBag::class), $this->container->get(ProcessExecutor::class));
    expect(fn () => box($tempest->run(...)))->toThrow(TypeError::class);

    $scheduler = $this->container->get(Scheduler::class);
    expect($scheduler)->toBeInstanceOf(RepairingScheduler::class);
    new RepairingScheduler($tempest)->run();

    expect(unserialize((string) file_get_contents($file)))->toBeArray()->toBeEmpty();
})->with(['empty' => '', 'cut short' => 'a:1:{s:12:"backup:dai']);

it('keeps the scheduler\'s file when it is whole', function () {
    $file = GenericScheduler::getCachePath();
    write_file($file, serialize(['backup:daily' => 1]));
    $this->container->config(new SchedulerConfig());

    $this->container->get(Scheduler::class)->run();

    expect(unserialize((string) file_get_contents($file)))->toBe(['backup:daily' => 1]);
});

it('keeps a block\'s own whitespace (Tempest puts a line break between the parts of a slot, and after a component)', function (string $template, string $html) {
    $file = $this->container->get(Paths::class)->pages('whitespace.php');
    file_put_contents($file, data: "<main>{$template}</main>");

    try {
        $this->visit('/whitespace')->assertOk()->assertSee("<main>{$html}</main>");
    } finally {
        delete($file);
    }
})->with([
    'formatting' => [
        '<x-block name="a" type="richtext" tag="p">See <a class="b" href="/">this</a>, <b>bold</b><br>&amp; <i>it</i>.</x-block>',
        '<p>See <a class="b" href="/">this</a>, <b>bold</b><br>&amp; <i>it</i>.</p>',
    ],
    'after a block' => [
        '<p>Write <x-block name="b" type="link" href="/x">to us</x-block>.</p>',
        '<p>Write <a href="/x">to us</a>.</p>',
    ],
]);

it('still compiles what is dynamic in a block\'s slot', function () {
    $file = $this->container->get(Paths::class)->pages('dynamic.php');
    file_put_contents($file, data: '<main><x-block name="a" type="richtext"><b>{{ 40 + 2 }}</b><a :href="\'/\' . 7">x</a><?= 8 ?>{!! \'<i>9</i>\' !!}</x-block></main>');

    try {
        $this
            ->visit('/dynamic')
            ->assertOk()
            ->assertSee('<b>42</b>')
            ->assertSee('href="/7"')
            ->assertSee('8')
            ->assertSee('<i>9</i>')
            ->assertNotSee('{{')
            ->assertNotSee(':href');
    } finally {
        delete($file);
    }
});

it('finishes a page while cache:clear runs (a compiled view includes its components by their path)', function () {
    $views = new CompiledViews(internal_storage_path('views'));
    $before = $views->directory();
    $file = $this->container->get(Paths::class)->pages('clearing.php');
    $clear = '\\Tempest\\Container\\get(\\' . SiteCommands::class . '::class)->clearCache()';
    file_put_contents($file, data: "<main>\n<i><?= __DIR__ ?></i><?php {$clear} ?>\n<x-block name=\"a\" tag=\"p\">After it</x-block></main>");

    try {
        $this->visit('/clearing')->assertOk()->assertSee("<i>{$before}</i>")->assertSee('<p>After it</p>');
    } finally {
        delete($file);
    }

    expect($views->directory())->not->toBe($before);
});

it('changes the session id with SessionManager::regenerate()', function () {
    $session = $this->container->get(Session::class);
    $before = (string) $session->id;

    $this->container->get(SessionManager::class)->regenerate($session);

    expect((string) $session->id)->not->toBe($before);
});

it('does not let template variables pose as component attributes (scoped variables are extracted into components)', function () {
    $this->page('leak', 'Leak test');
    $this->actingAsEditor();

    $html = html_entity_decode((string) $this->visit('/leak')->body);

    expect($html)
        ->not
        ->toContain('LEAKED')
        ->toContain('<title>Leak test')
        ->toContain('data-lapis-type="text"')
        ->toMatch('/data-lapis-scope="page:\d+"/');
});

it('posts form fields past Tempest\'s client (GenericHttpClient decodes every body as JSON)', function () {
    $factory = new GuzzleHttp\Psr7\HttpFactory();
    $client = MockClient::fake(['https://api.example/verify' => MockClient::response(['success' => true])]);
    $tempest = new GenericHttpClient(new Psr18Driver(client: $client, uriFactory: $factory, requestFactory: $factory, streamFactory: $factory));

    // When this stops throwing, TempestHttpFetcher::postForm() can use Tempest's client like postJson().
    $sent = true;

    try {
        $tempest->post('https://api.example/verify', ['Content-Type' => 'application/x-www-form-urlencoded'], 'secret=s&response=r');
    } catch (Throwable) {
        $sent = false;
    }

    expect($sent)->toBeFalse();
    expect(
        new Lapis\Assets\TempestHttpFetcher(calls: $client)
            // @mago-expect lint:no-literal-password made-up test data, no real secret.
            ->postForm('https://api.example/verify', ['secret' => 's'])
            ->json(),
    )->toBe(['success' => true]);
});
