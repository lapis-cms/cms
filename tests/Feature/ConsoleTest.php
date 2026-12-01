<?php

declare(strict_types=1);

use Lapis\Auth\Auth;
use Lapis\Console\TempestCommands;
use Lapis\Events\DoctorChecking;
use Tempest\EventBus\EventBus;

it('creates an editor account', function () {
    $this->console->call('user:create --email=new@example.com --name=New --password=long-secret')->assertSuccess();

    expect($this->container->get(Auth::class)->attempt('new@example.com', 'long-secret'))->toBeTrue();
});

it('refuses short passwords and bad e-mails', function (string $args) {
    $this->console->call("user:create {$args}")->assertInvalid();
})->with([
    // @mago-expect lint:no-literal-password made-up test data, no real secret.
    'short password' => '--email=a@example.com --name=A --password=short',
    'bad e-mail' => '--email=not-an-email --name=A --password=long-secret',
]);

it('refuses duplicate accounts', function () {
    $this->container->get(Auth::class)->createUser('twin@example.com', 'long-secret');

    $this->console->call('user:create --email=TWIN@example.com --name=A --password=long-secret')->assertInvalid();
});

it('changes a password', function () {
    $this->container->get(Auth::class)->createUser('secret@example.com', 'old-secret-1');

    $this->console->call('user:password --email=secret@example.com --password=uj-secret-12')->assertSuccess();

    expect($this->container->get(Auth::class)->attempt('secret@example.com', 'uj-secret-12'))->toBeTrue();
});

it('lists the routes', function () {
    $this->console->call('routes')->assertSuccess()->assertContains('blog/[slug]')->assertContains('docs/[...path]');
});

it('checks production readiness with doctor', function () {
    $this->console
        ->call('doctor')
        ->assertContains('SIGNING_KEY')
        ->assertContains('ext-pdo_' . (in_array(getenv('DB_CONNECTION'), ['mysql', 'pgsql'], strict: true) ? getenv('DB_CONNECTION') : 'sqlite'))
        ->assertContains('schedule:run');
});

it('fails doctor without editors', function () {
    $this->console->call('doctor')->assertError()->assertContains('./lapis user:create');
});

it('passes doctor once there is an editor', function () {
    $this->container->get(Auth::class)->createUser('van@example.com', 'long-secret');

    $this->console->call('doctor')->assertSuccess();
});

it('shows the checks of plugins in doctor', function () {
    $this->container->get(Auth::class)->createUser('doc@example.com', 'long-secret');
    $this->container->get(EventBus::class)->listen(fn (DoctorChecking $event) => $event->check('warn', 'Tailwind', 'not built'));

    $this->console->call('doctor')->assertSuccess()->assertContains('Tailwind')->assertContains('not built');
});

it('fails doctor when a plugin check fails', function () {
    $this->container->get(Auth::class)->createUser('doc@example.com', 'long-secret');
    $this->container->get(EventBus::class)->listen(fn (DoctorChecking $event) => $event->check('fail', 'Tailwind', 'no binary'));

    $this->console->call('doctor')->assertError()->assertContains('no binary');
});

it('refuses unknown doctor statuses', function () {
    new DoctorChecking(production: false)->check('maybe', 'X', 'y');
})->throws(Lapis\SiteCodeWasInvalid::class, 'Unknown doctor status');

it('shows the memory limit for images in doctor', function () {
    $this->console->call('doctor')->assertContains('Memory (images)');
});

it("lists only Lapis's commands, Tempest's under ./lapis tempest", function () {
    $overview = $this->console->call('')->assertSuccess();
    $overview->assertContains('doctor')->assertContains('schedule:run')->assertDoesNotContain('make:controller')->assertDoesNotContain('static:generate');

    $this->console
        ->call('tempest')
        ->assertSuccess()
        ->assertContains('make:controller')
        ->assertContains('migrate:up')
        ->assertDoesNotContain('doctor')
        ->assertDoesNotContain('_complete');

    // Hidden, not gone: the old names still run.
    $this->console->call('cache:status')->assertSuccess();
});

it('passes ./lapis tempest <command> on with every argument', function () {
    expect(TempestCommands::arguments(['lapis', 'tempest', 'migrate:down', '--force', 'x']))
        ->toBe(['lapis', 'migrate:down', '--force', 'x'])
        ->and(TempestCommands::arguments(['lapis', 'tempest']))
        ->toBe(['lapis', 'tempest'])
        ->and(TempestCommands::arguments(['lapis', 'tempest', '--help']))
        ->toBe(['lapis', 'tempest', '--help'])
        ->and(TempestCommands::arguments(['lapis', 'doctor']))
        ->toBe(['lapis', 'doctor']);
});
