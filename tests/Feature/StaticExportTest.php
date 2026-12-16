<?php

declare(strict_types=1);

use Lapis\Content\PageRepository;
use Lapis\Export\StaticExporter;
use Lapis\LapisConfig;

use function Tempest\Support\Filesystem\delete_directory;

// Each test exports into its own folder outside the site.
beforeEach(function () {
    $this->out = sys_get_temp_dir() . '/lapis-export-' . bin2hex(random_bytes(4));
});

afterEach(function () {
    $exists = is_dir($this->out);

    if ($exists) {
        delete_directory($this->out);
    }
});

it('exports the home page, pages, sitemap, robots and 404 to clean URLs', function () {
    $this->page('about', 'About us');
    $this->page('blog/first', 'First post', type: 'post');
    $out = $this->out;

    $result = $this->container->get(StaticExporter::class)->export($out);

    expect($result['output'])
        ->toBe($out)
        ->and($result['pages'])
        ->toBeGreaterThan(3)
        ->and("{$out}/index.html")
        ->toBeFile()
        ->and(file_get_contents("{$out}/about/index.html"))
        ->toContain('About us')
        ->and("{$out}/blog/first/index.html")
        ->toBeFile()
        ->and(file_get_contents("{$out}/sitemap.xml"))
        ->toContain('<urlset')
        ->toContain('about')
        ->and("{$out}/robots.txt")
        ->toBeFile()
        ->and(file_get_contents("{$out}/404.html"))
        ->toContain('No such page');
});

it('exports the routes of #[Paths] functions and extension routes', function () {
    $this->table('products')->create(['name' => 'Widget', 'slug' => 'widget', 'price' => 5, 'available' => true]);
    $out = $this->out;

    $this->container->get(StaticExporter::class)->export($out);

    expect(file_get_contents("{$out}/products/widget/index.html"))->toContain('Widget')->and("{$out}/feed.xml")->toBeFile();
});

it('copies public files and uploads but never scripts or the editor', function () {
    $upload = $this->upload('photo.png');
    $out = $this->out;

    $result = $this->container->get(StaticExporter::class)->export($out);

    expect("{$out}/static-export.txt")
        ->toBeFile()
        ->and($result['assets'])
        ->toBeGreaterThan(1)
        ->and("{$out}{$upload['url']}")
        ->toBeFile()
        ->and("{$out}/index.php")
        ->not->toBeFile()->and("{$out}/_lapis")
        ->not->toBeDirectory()->and(glob("{$out}/**/*.php"))->toBeEmpty();
});

it('leaves out drafts and trashed pages', function () {
    $this->page('draft-page', 'Draft', status: 'draft');
    $this->page('gone', 'Gone');
    $this->container->get(PageRepository::class)->trash('gone');
    $out = $this->out;

    $this->container->get(StaticExporter::class)->export($out);

    expect("{$out}/draft-page")->not->toBeDirectory()->and("{$out}/gone")->not->toBeDirectory();
});

it('uses --base-url for canonicals and the sitemap without leaving it in the page cache', function () {
    $this->page('about', 'About us');
    $out = $this->out;

    $this->container->get(StaticExporter::class)->export($out, baseUrl: 'https://static.example/');

    expect(file_get_contents("{$out}/about/index.html"))
        ->toContain('href="https://static.example/about"')
        ->and(file_get_contents("{$out}/sitemap.xml"))
        ->toContain('<loc>https://static.example/about</loc>')
        ->and((string) $this->visit('/about')->body)
        ->not->toContain('static.example');
});

it('empties the output folder with --clean and keeps it without', function () {
    $out = $this->out;
    mkdir($out);
    file_put_contents("{$out}/old.html", data: 'old');

    $this->container->get(StaticExporter::class)->export($out);
    expect("{$out}/old.html")->toBeFile();

    $this->container->get(StaticExporter::class)->export($out, clean: true);
    expect("{$out}/old.html")->not->toBeFile()->and("{$out}/index.html")->toBeFile();
});

it('refuses dangerous output folders', function (string $output) {
    $output = str_replace('{root}', $this->paths->root, $output);

    expect(fn () => $this->container->get(StaticExporter::class)->export($output, clean: true))->toThrow(InvalidArgumentException::class);
    expect($this->paths->root('pages'))->toBeDirectory();
})->with([
    'filesystem root' => '/',
    'site root' => '{root}',
    'site folder' => 'pages',
    'above the site' => '{root}/..',
    'parent traversal' => '../dist',
    'folder above' => dirname(__DIR__),
]);

it('exports every language under its prefix', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $pages = $this->container->get(PageRepository::class);
    $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'about');
    $pages->create('about', 'About', status: 'published', locale: 'en', translationGroup: 'about');
    $out = $this->out;

    $this->container->get(StaticExporter::class)->export($out);

    expect(file_get_contents("{$out}/rolunk/index.html"))->toContain('Rólunk')->and(file_get_contents("{$out}/en/about/index.html"))->toContain('About');
});

it('prints a summary with ./lapis export', function () {
    $this->page('about', 'About us');
    $out = $this->out;

    $this->console
        ->call("export --output={$out}")
        ->assertSuccess()
        ->assertContains('pages:')
        ->assertContains('assets:')
        ->assertContains($out);
    expect("{$out}/about/index.html")->toBeFile();
});

it('fails ./lapis export for an unsafe folder', function () {
    $this->console->call('export --output=/')->assertInvalid()->assertContains('Refusing');
});
