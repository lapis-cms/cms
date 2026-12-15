<?php

declare(strict_types=1);

use Lapis\Forms\Form;

it('makes a form the site can load', function () {
    $this->console->call('make:form newsletter')->assertSuccess()->assertContains('forms/newsletter.php');

    expect(include $this->paths->root('forms/newsletter.php'))->toBeInstanceOf(Form::class);
    unlink($this->paths->root('forms/newsletter.php'));
});

it('makes nested pages with layout and blocks', function () {
    $this->console->call('make:page made/deep/[slug]')->assertSuccess();
    $file = $this->paths->root('pages/made/deep/[slug].php');

    expect(file_get_contents($file))->toContain('<x-layout>', 'name="title"', 'type="richtext"');
    unlink($file);
    rmdir(dirname($file));
    rmdir(dirname($file, levels: 2));
});

it('makes block and plugin classes that lint', function (string $command, string $file, string $needle) {
    $this->console->call($command)->assertSuccess();
    $path = $this->paths->root($file);

    exec('php -l ' . escapeshellarg($path) . ' 2>&1', $_out, $code);
    expect($code)->toBe(0)->and(file_get_contents($path))->toContain('implements Plugin', $needle);
    unlink($path);
})->with([
    'block' => ['make:block my-quote', 'app/Blocks/MyQuoteBlock.php', "blockType('my-quote'"],
    'plugin' => ['make:plugin my-tool', 'app/Plugins/MyToolPlugin.php', "return 'my-tool'"],
]);

it('refuses to overwrite', function (string $command) {
    $this->console->call($command)->assertSuccess();
    $this->console->call($command)->assertInvalid()->assertContains('Already exists');
    // cleanup
    foreach (['forms/dup.php', 'pages/dup.php', 'app/Blocks/DupBlock.php', 'app/Plugins/DupPlugin.php'] as $f) {
        is_file($this->paths->root($f)) && unlink($this->paths->root($f));
    }
})->with(['make:form dup', 'make:page dup', 'make:block dup', 'make:plugin dup']);

it('refuses bad names', function (string $command) {
    $this->console->call($command)->assertInvalid();
})->with([
    'form traversal' => 'make:form ../evil',
    'form reserved' => 'make:form _lapis',
    'form upper' => 'make:form Contact',
    'page traversal' => 'make:page ../evil',
    'page mid traversal' => 'make:page a/../b',
    'page underscore' => 'make:page _lapis/x',
    'page absolute' => 'make:page /etc/x',
    'block traversal' => 'make:block ../evil',
    'block built-in' => 'make:block richtext',
    'plugin spaces' => 'make:plugin "my plugin"',
]);
