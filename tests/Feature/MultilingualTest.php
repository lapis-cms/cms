<?php

declare(strict_types=1);

use Lapis\Content\BlockRepository;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Seo\IndexNow;
use Lapis\Seo\Redirects;
use Lapis\Seo\Seo;
use Lapis\Seo\Sitemap;
use Lapis\Settings\Fields\Rows;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Settings;
use Lapis\SiteCodeWasInvalid;
use Lapis\View\Cms;
use Lapis\View\EditorStrings;
use Tempest\Http\Status;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;

// ---------------------------------------------------------------------------
// 1. LapisConfig validation
// ---------------------------------------------------------------------------

it('treats an empty locales list as single-language and exposes the default locale', function () {
    $default = new LapisConfig();
    $hungarian = new LapisConfig(locale: 'hu');
    $single = new LapisConfig(locale: 'hu', locales: ['hu' => 'Magyar']);

    expect($default->isMultilingual())
        ->toBeFalse()
        ->and($default->activeLocales())
        ->toBe(['en' => 'en'])
        ->and($default->hasLocale('en'))
        ->toBeTrue()
        ->and($default->hasLocale('hu'))
        ->toBeFalse()
        ->and($default->effectiveEditorLocale())
        ->toBe('en')
        ->and($hungarian->isMultilingual())
        ->toBeFalse()
        ->and($hungarian->activeLocales())
        ->toBe(['hu' => 'hu'])
        ->and($hungarian->effectiveEditorLocale())
        ->toBe('hu')
        ->and($single->isMultilingual())
        ->toBeFalse()
        ->and($single->activeLocales())
        ->toBe(['hu' => 'Magyar']);
});

it('accepts valid multilingual configurations including regional codes and editorLocale', function () {
    $config = new LapisConfig(
        locale: 'hu',
        locales: ['hu' => 'Magyar', 'en' => 'English', 'pt-br' => 'Português (Brasil)'],
        prefixDefaultLocale: true,
        editorLocale: 'pt-br',
    );

    expect($config->isMultilingual())
        ->toBeTrue()
        ->and($config->activeLocales())
        ->toBe(['hu' => 'Magyar', 'en' => 'English', 'pt-br' => 'Português (Brasil)'])
        ->and($config->hasLocale('hu'))
        ->toBeTrue()
        ->and($config->hasLocale('pt-br'))
        ->toBeTrue()
        ->and($config->hasLocale('de'))
        ->toBeFalse()
        ->and($config->effectiveEditorLocale())
        ->toBe('pt-br');
});

it('rejects invalid locale codes and empty display names in locales', function (array $locales) {
    new LapisConfig(locale: 'hu', locales: $locales);
})
    ->throws(SiteCodeWasInvalid::class)
    ->with([
        'underscore region' => [['hu' => 'Magyar', 'en_US' => 'English']],
        'three letter code' => [['hu' => 'Magyar', 'eng' => 'English']],
        'uppercase code' => [['hu' => 'Magyar', 'EN' => 'English']],
        'trailing dash' => [['hu' => 'Magyar', 'en-' => 'English']],
        'empty code' => [['hu' => 'Magyar', '' => 'English']],
        'empty name' => [['hu' => '', 'en' => 'English']],
        'whitespace name' => [['hu' => 'Magyar', 'en' => '   ']],
    ]);

it('requires the default locale to be present in locales when locales is non-empty', function () {
    new LapisConfig(locale: 'de', locales: ['hu' => 'Magyar', 'en' => 'English']);
})->throws(SiteCodeWasInvalid::class, "locale 'de' must be a key in locales");

it('rejects an invalid editorLocale', function (string $editorLocale) {
    new LapisConfig(editorLocale: $editorLocale);
})
    ->throws(SiteCodeWasInvalid::class)
    ->with(['EN', 'en_US', 'english', '']);

// ---------------------------------------------------------------------------
// 2. LocaleContext
// ---------------------------------------------------------------------------

it('builds and strips localized URLs with prefixDefaultLocale false and true', function () {
    $config = $this->container->get(LapisConfig::class);
    $locales = $this->container->get(LocaleContext::class);

    // Single-language: no prefixes added or stripped.
    expect($locales->url('about'))
        ->toBe('/about')
        ->and($locales->url(''))
        ->toBe('/')
        ->and($locales->stripPrefix('en/about'))
        ->toBe(['locale' => 'en', 'path' => 'en/about', 'prefixed' => false]);

    // Multilingual, prefixDefaultLocale: false.
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->prefixDefaultLocale = false;

    expect($locales->url('rolunk'))
        ->toBe('/rolunk')
        ->and($locales->url(''))
        ->toBe('/')
        ->and($locales->url('about', 'en'))
        ->toBe('/en/about')
        ->and($locales->url('', 'en'))
        ->toBe('/en')
        ->and($locales->url('/about/?utm=1#top', 'en'))
        ->toBe('/en/about?utm=1#top')
        ->and($locales->url('https://example.com/a', 'en'))
        ->toBe('https://example.com/a')
        ->and($locales->url('mailto:hi@example.com', 'en'))
        ->toBe('mailto:hi@example.com')
        ->and($locales->url('#section', 'en'))
        ->toBe('#section')
        ->and($locales->url('//cdn.example.com/app.js', 'en'))
        ->toBe('//cdn.example.com/app.js');

    expect($locales->stripPrefix(''))
        ->toBe(['locale' => 'hu', 'path' => '', 'prefixed' => false])
        ->and($locales->stripPrefix('rolunk'))
        ->toBe(['locale' => 'hu', 'path' => 'rolunk', 'prefixed' => false])
        ->and($locales->stripPrefix('hu'))
        ->toBe(['locale' => 'hu', 'path' => '', 'prefixed' => true])
        ->and($locales->stripPrefix('/hu/rolunk/'))
        ->toBe(['locale' => 'hu', 'path' => 'rolunk', 'prefixed' => true])
        ->and($locales->stripPrefix('en'))
        ->toBe(['locale' => 'en', 'path' => '', 'prefixed' => true])
        ->and($locales->stripPrefix('en/about'))
        ->toBe(['locale' => 'en', 'path' => 'about', 'prefixed' => true])
        ->and($locales->stripPrefix('english'))
        ->toBe(['locale' => 'hu', 'path' => 'english', 'prefixed' => false]);

    // Multilingual, prefixDefaultLocale: true.
    $config->prefixDefaultLocale = true;

    expect($locales->url('rolunk', 'hu'))
        ->toBe('/hu/rolunk')
        ->and($locales->url('', 'hu'))
        ->toBe('/hu')
        ->and($locales->url('about', 'en'))
        ->toBe('/en/about')
        ->and($locales->url('', 'en'))
        ->toBe('/en');

    expect(fn () => $locales->url('about', 'fr'))->toThrow(SiteCodeWasInvalid::class);
});

it('computes global block scopes and syncs IntlConfig when switching locales', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $locales = $this->container->get(LocaleContext::class);
    $intl = $this->container->get(IntlConfig::class);

    expect($locales->globalScope('hu'))
        ->toBe(BlockRepository::GLOBAL)
        ->and($locales->globalScope('en'))
        ->toBe('global:en');

    $locales->switch('hu');
    expect($locales->current())
        ->toBe('hu')
        ->and($intl->currentLocale)
        ->toBe(Locale::HUNGARIAN)
        ->and($locales->globalScope())
        ->toBe(BlockRepository::GLOBAL);

    $locales->switch('en');
    expect($locales->current())
        ->toBe('en')
        ->and($intl->currentLocale)
        ->toBe(Locale::ENGLISH)
        ->and($locales->globalScope())
        ->toBe('global:en');

    expect(fn () => $locales->globalScope('zz'))->toThrow(SiteCodeWasInvalid::class);
    expect(fn () => $locales->switch('zz'))->toThrow(InvalidArgumentException::class);
});

it('restores the previous locale in runInLocale even when an exception is thrown', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $locales = $this->container->get(LocaleContext::class);
    $intl = $this->container->get(IntlConfig::class);
    $locales->switch('hu');

    $result = $locales->runInLocale('en', function () use ($locales, $intl): string {
        expect($locales->current())
            ->toBe('en')
            ->and($intl->currentLocale)
            ->toBe(Locale::ENGLISH);

        return 'done';
    });

    expect($result)
        ->toBe('done')
        ->and($locales->current())
        ->toBe('hu')
        ->and($intl->currentLocale)
        ->toBe(Locale::HUNGARIAN);

    try {
        $locales->runInLocale('en', static function (): never {
            throw new RuntimeException('boom');
        });
        test()->fail('Expected RuntimeException');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toBe('boom');
    }

    expect($locales->current())
        ->toBe('hu')
        ->and($intl->currentLocale)
        ->toBe(Locale::HUNGARIAN);
});

it('maps content locale codes to Tempest Locale with region and primary-language fallback', function () {
    expect(LocaleContext::toTempestLocale('pt-br'))
        ->toBe(Locale::PORTUGUESE_BRAZIL)
        ->and(LocaleContext::toTempestLocale('hu'))
        ->toBe(Locale::HUNGARIAN)
        ->and(LocaleContext::toTempestLocale('en'))
        ->toBe(Locale::ENGLISH)
        ->and(LocaleContext::toTempestLocale('de-xx'))
        ->toBe(Locale::GERMAN)
        ->and(LocaleContext::toTempestLocale('zz'))
        ->toBe(Locale::ENGLISH);
});

// ---------------------------------------------------------------------------
// 3. Routing & Prefix Redirects
// ---------------------------------------------------------------------------

it('serves default locale pages without prefix and non-default locale pages with prefix', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $this->visit('/')->assertOk()->assertSee('<html lang="hu">');
    $this->visit('/en')->assertOk()->assertSee('<html lang="en">');
    $this->visit('/contact')->assertOk()->assertSee('<html lang="hu">');
    $this->visit('/en/contact')->assertOk()->assertSee('<html lang="en">');

    $config->prefixDefaultLocale = true;
    $this->visit('/hu')->assertOk()->assertSee('<html lang="hu">');
    $this->visit('/hu/contact')->assertOk()->assertSee('<html lang="hu">');
});

it('redirects the default locale prefix with 301 when prefixDefaultLocale is false', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->prefixDefaultLocale = false;

    $this->visit('/hu')->assertStatus(Status::MOVED_PERMANENTLY)->assertHeaderContains('Location', '/');
    $this->visit('/hu/rolunk')->assertStatus(Status::MOVED_PERMANENTLY)->assertHeaderContains('Location', '/rolunk');
    $this
        ->visit('/hu/rolunk', ['utm' => 'spring', 'ref' => 'nav'])
        ->assertStatus(Status::MOVED_PERMANENTLY)
        ->assertHeaderContains('Location', '/rolunk?utm=spring&ref=nav');
});

it('redirects bare / with 302 using Accept-Language and Vary when prefixDefaultLocale is true', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->prefixDefaultLocale = true;

    $en = $this->visit('/', headers: ['Accept-Language' => 'en-US,en;q=0.9,hu;q=0.8']);
    $en->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/en');
    $this->assertHeaderContains($en, 'Vary', 'Accept-Language');

    $hu = $this->visit('/', headers: ['Accept-Language' => 'hu-HU,hu;q=0.9']);
    $hu->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/hu');
    $this->assertHeaderContains($hu, 'Vary', 'Accept-Language');

    $weighted = $this->visit('/', headers: ['Accept-Language' => 'hu;q=0.4,en;q=0.9']);
    $weighted->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/en');

    $fallback = $this->visit('/', headers: ['Accept-Language' => 'fr-FR,fr;q=0.9']);
    $fallback->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/hu');

    $withQuery = $this->visit('/', ['utm' => 'camp'], ['Accept-Language' => 'en']);
    $withQuery->assertStatus(Status::FOUND)->assertHeaderContains('Location', '/en?utm=camp');
    $this->assertHeaderContains($withQuery, 'Vary', 'Accept-Language');
});

it('routes translated slugs for linked dynamic pages by locale', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'about-group');
    $pages->create('about', 'About Us', status: 'published', locale: 'en', translationGroup: 'about-group');

    $this->assertSeeText($this->visit('/rolunk')->assertOk(), 'Rólunk');
    $this->assertSeeText($this->visit('/en/about')->assertOk(), 'About Us');
    $this->visit('/about')->assertNotFound();
    $this->visit('/en/rolunk')->assertNotFound();
});

it('stores identical paths across different locales without a UNIQUE conflict', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $hu = $pages->create('blog/hello', 'Helló világ', type: 'post', status: 'published', locale: 'hu');
    $en = $pages->create('blog/hello', 'Hello world', type: 'post', status: 'published', locale: 'en');

    expect($hu->id)->not->toBe($en->id);
    $this->assertSeeText($this->visit('/blog/hello')->assertOk(), 'Helló világ');
    $this->assertSeeText($this->visit('/en/blog/hello')->assertOk(), 'Hello world');
});

// ---------------------------------------------------------------------------
// 4. Blocks & Global Scopes
// ---------------------------------------------------------------------------

it('isolates global blocks per locale and renders template default when unfilled', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $this->globals(['footer_note' => 'Magyar lábléc']);

    $huHome = $this->visit('/')->assertOk();
    $this->assertSeeText($huHome, 'Magyar lábléc')->assertDontSeeText($huHome, 'Default footer');

    // Unfilled global:en renders the template default, never falling back to global.
    $enHome = $this->visit('/en')->assertOk();
    $this->assertSeeText($enHome, 'Default footer')->assertDontSeeText($enHome, 'Magyar lábléc');

    $cms = $this->container->get(Cms::class);
    $this->container->get(LocaleContext::class)->switch('en');
    expect($cms->global('footer_note', 'Template fallback'))->toBe('Template fallback');

    // Saving global:en leaves global intact and isolates both.
    $blocks = $this->container->get(BlockRepository::class);
    $blocks->saveDraft('global:en', 'footer_note', 'text', 'English footer');
    $blocks->publish(['global:en']);

    $huAfter = $this->visit('/')->assertOk();
    $this->assertSeeText($huAfter, 'Magyar lábléc')->assertDontSeeText($huAfter, 'English footer');

    $enAfter = $this->visit('/en')->assertOk();
    $this->assertSeeText($enAfter, 'English footer')->assertDontSeeText($enAfter, 'Magyar lábléc');
});

it('isolates page blocks per locale page scope', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $locales = $this->container->get(LocaleContext::class);
    $locales->runInLocale('hu', function (): void {
        $this->page('blog/story', 'Történet')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Magyar tartalom</p>']]);
    });
    $locales->runInLocale('en', function (): void {
        $this->page('blog/story', 'Story')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>English content</p>']]);
    });

    $huResponse = $this->visit('/blog/story')->assertOk();
    $this->assertSeeText($huResponse, 'Magyar tartalom')->assertDontSeeText($huResponse, 'English content');

    $enResponse = $this->visit('/en/blog/story')->assertOk();
    $this->assertSeeText($enResponse, 'English content')->assertDontSeeText($enResponse, 'Magyar tartalom');
});

// ---------------------------------------------------------------------------
// 5. Settings Translations
// ---------------------------------------------------------------------------

it('stores translatable settings per locale with fallback and deletes empty translations', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->settings = [
        ...$config->settings,
        'tagline' => new Text('Tagline', default: 'Default tagline', translatable: true),
    ];

    $settings = $this->container->get(Settings::class);
    $db = $this->container->get(Db::class);

    // Falls back to field default when nothing is saved yet.
    expect($settings->get('tagline', locale: 'hu'))
        ->toBe('Default tagline')
        ->and($settings->get('tagline', locale: 'en'))
        ->toBe('Default tagline');

    // Saving in default locale updates settings; non-default locale falls back to default locale.
    $settings->save(['tagline' => 'Magyar szlogen'], 'hu');

    expect($settings->get('tagline', locale: 'hu'))
        ->toBe('Magyar szlogen')
        ->and($settings->get('tagline', locale: 'en'))
        ->toBe('Magyar szlogen')
        ->and($db->value('SELECT COUNT(*) FROM setting_translations'))
        ->toBe(0);

    // Saving in non-default locale stores in setting_translations without touching default locale.
    $settings->save(['tagline' => 'English tagline'], 'en');

    expect($settings->get('tagline', locale: 'hu'))
        ->toBe('Magyar szlogen')
        ->and($settings->get('tagline', locale: 'en'))
        ->toBe('English tagline')
        ->and($db->value("SELECT COUNT(*) FROM setting_translations WHERE \"key\" = 'tagline' AND locale = 'en'"))
        ->toBe(1);

    // Saving an empty string in non-default locale deletes the translation row and resumes fallback.
    $settings->save(['tagline' => ''], 'en');

    expect($db->value("SELECT COUNT(*) FROM setting_translations WHERE \"key\" = 'tagline' AND locale = 'en'"))
        ->toBe(0)
        ->and($settings->get('tagline', locale: 'en'))
        ->toBe('Magyar szlogen');
});

it('saves non-translatable settings globally even when saving from a non-default locale', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->settings = [
        ...$config->settings,
        'phone' => new Text('Phone', default: '+36 1 000 0000', translatable: false),
    ];

    $settings = $this->container->get(Settings::class);
    $db = $this->container->get(Db::class);

    $settings->save(['phone' => '+36 70 123 4567'], 'en');

    expect($settings->get('phone', locale: 'hu'))
        ->toBe('+36 70 123 4567')
        ->and($settings->get('phone', locale: 'en'))
        ->toBe('+36 70 123 4567')
        ->and($db->value('SELECT COUNT(*) FROM setting_translations'))
        ->toBe(0);
});

it('rejects translatable child fields inside Rows with SiteCodeWasInvalid', function () {
    $allowed = new Rows('Social links', fields: ['label' => new Text('Label')], translatable: true);
    expect($allowed->translatable)->toBeTrue();

    new Rows('Social links', fields: ['label' => new Text('Label', translatable: true)]);
})->throws(SiteCodeWasInvalid::class, 'cannot be translatable');

// ---------------------------------------------------------------------------
// 6. Cms helper
// ---------------------------------------------------------------------------

it('filters pages and menu by active locale and exposes locale helpers on $cms', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $huPage = $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu');
    $pages->update($huPage, ['meta' => ['in_menu' => true, 'menu_label' => 'Rólunk']]);

    $enPage = $pages->create('about', 'About', status: 'published', locale: 'en');
    $pages->update($enPage, ['meta' => ['in_menu' => true, 'menu_label' => 'About']]);

    $cms = $this->container->get(Cms::class);
    $locales = $this->container->get(LocaleContext::class);

    $locales->switch('hu');
    expect($cms->locale())
        ->toBe('hu')
        ->and($cms->locales())
        ->toBe(['hu' => 'Magyar', 'en' => 'English'])
        ->and($cms->url('rolunk'))
        ->toBe('/rolunk')
        ->and($cms->url('about', 'en'))
        ->toBe('/en/about')
        ->and(array_column($cms->pages(), 'path'))
        ->toBe(['rolunk'])
        ->and($cms->menu())
        ->toBe([['label' => 'Rólunk', 'url' => '/rolunk', 'active' => false]]);

    $locales->switch('en');
    expect($cms->locale())
        ->toBe('en')
        ->and($cms->url('about'))
        ->toBe('/en/about')
        ->and(array_column($cms->pages(), 'path'))
        ->toBe(['about'])
        ->and($cms->menu())
        ->toBe([['label' => 'About', 'url' => '/en/about', 'active' => false]]);

    expect(array_column($cms->pages(order: 'path', locale: 'all'), 'path'))->toBe(['about', 'rolunk']);
});

it('routes language switcher alternates to locale home by default when linkTranslations is false', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English', 'de' => 'Deutsch'];

    $pages = $this->container->get(PageRepository::class);
    $hu = $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'g-default');
    $pages->create('about', 'About', status: 'published', locale: 'en', translationGroup: 'g-default');

    $cms = $this->container->get(Cms::class);
    $this->container->get(LocaleContext::class)->switch('hu');

    expect($cms->alternates($hu))->toBe([
        ['locale' => 'hu', 'name' => 'Magyar', 'url' => '/', 'current' => true, 'exists' => true],
        ['locale' => 'en', 'name' => 'English', 'url' => '/en', 'current' => false, 'exists' => true],
        ['locale' => 'de', 'name' => 'Deutsch', 'url' => '/de', 'current' => false, 'exists' => true],
    ]);

    // Subpages omit per-page hreflang when linkTranslations is false.
    $html = (string) $this->visit('/rolunk')->assertOk()->body;
    expect($html)
        ->not->toContain('rel="alternate" hreflang=')
        ->not->toContain('og:locale:alternate');

    // Editor state exposes linkTranslations: false with home URLs.
    $this->actingAsEditor();
    $state = $this->editorState('/rolunk');
    expect($state['linkTranslations'])->toBeFalse()->and($state['translations']['en']['url'])->toBe('/en');
});

it('builds alternates for published, draft, and missing translations', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English', 'de' => 'Deutsch'];
    $config->linkTranslations = true;

    $pages = $this->container->get(PageRepository::class);
    $hu = $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'g-about');
    $en = $pages->create('about', 'About', status: 'draft', locale: 'en', translationGroup: 'g-about');

    $cms = $this->container->get(Cms::class);
    $this->container->get(LocaleContext::class)->switch('hu');

    // Guest: draft EN and missing DE both fall back to locale home with exists = false.
    expect($cms->alternates($hu))->toBe([
        ['locale' => 'hu', 'name' => 'Magyar', 'url' => '/rolunk', 'current' => true, 'exists' => true],
        ['locale' => 'en', 'name' => 'English', 'url' => '/en', 'current' => false, 'exists' => false],
        ['locale' => 'de', 'name' => 'Deutsch', 'url' => '/de', 'current' => false, 'exists' => false],
    ]);

    // Editor: sees draft EN translation URL with exists = true.
    $this->actingAsEditor();
    expect($cms->alternates($hu)[1])->toBe([
        'locale' => 'en',
        'name' => 'English',
        'url' => '/en/about',
        'current' => false,
        'exists' => true,
    ]);

    // Once published, guests see the EN translation URL too.
    $this->asGuest();
    $pages->update($en, ['status' => 'published']);
    expect($cms->alternates($hu)[1])->toBe([
        'locale' => 'en',
        'name' => 'English',
        'url' => '/en/about',
        'current' => false,
        'exists' => true,
    ]);
});

it('matches locale home /en exactly in $cms->active()', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $enAbout = $pages->create('about', 'About', status: 'published', locale: 'en');
    $enPost = $pages->create('blog/first', 'First', type: 'post', status: 'published', locale: 'en');

    $cms = $this->container->get(Cms::class);
    $locales = $this->container->get(LocaleContext::class);
    $locales->switch('en');

    // Locale home /en: exact match only.
    $cms->page = null;
    expect($cms->active('/en'))
        ->toBeTrue()
        ->and($cms->active('/en/about'))
        ->toBeFalse()
        ->and($cms->active('/'))
        ->toBeFalse();

    // Subpage /en/about: /en must NOT be active as a parent prefix.
    $cms->page = $enAbout;
    expect($cms->active('/en'))
        ->toBeFalse()
        ->and($cms->active('/en/about'))
        ->toBeTrue()
        ->and($cms->active('/en/about', exact: true))
        ->toBeTrue()
        ->and($cms->active('/'))
        ->toBeFalse();

    // Nested page /en/blog/first: /en/blog is active, /en is still false.
    $cms->page = $enPost;
    expect($cms->active('/en/blog'))
        ->toBeTrue()
        ->and($cms->active('/en'))
        ->toBeFalse();
});

// ---------------------------------------------------------------------------
// 7. SEO, Sitemap & RedirectMovedPages
// ---------------------------------------------------------------------------

it('emits hreflang, x-default, og:locale and og:locale:alternate in multilingual mode and omits alternates in single-language mode', function () {
    // Single-language mode: no hreflang, x-default, or og:locale:alternate.
    $this->page('about-us', 'About us');
    $singleHtml = (string) $this->visit('/about-us')->assertOk()->body;

    expect($singleHtml)
        ->not->toContain('hreflang=')
        ->not->toContain('x-default')
        ->not->toContain('og:locale:alternate');

    // Multilingual mode with linkTranslations enabled.
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->linkTranslations = true;

    $pages = $this->container->get(PageRepository::class);
    $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'seo-about');
    $en = $pages->create('about', 'About', status: 'draft', locale: 'en', translationGroup: 'seo-about');

    // Draft translation is excluded from hreflang and og:locale:alternate.
    $huDraftEnHtml = (string) $this->visit('/rolunk')->assertOk()->body;
    expect($huDraftEnHtml)
        ->toContain('property="og:locale" content="hu_HU"')
        ->toContain('hreflang="hu" href="/rolunk"')
        ->toContain('hreflang="x-default" href="/rolunk"')
        ->not->toContain('hreflang="en"')
        ->not->toContain('og:locale:alternate');

    // Publish EN translation: both pages emit hreflang, x-default, og:locale and og:locale:alternate.
    $pages->update($en, ['status' => 'published']);

    $huHtml = (string) $this->visit('/rolunk')->assertOk()->body;
    expect($huHtml)
        ->toContain('property="og:locale" content="hu_HU"')
        ->toContain('property="og:locale:alternate" content="en_US"')
        ->toContain('<link rel="alternate" hreflang="hu" href="/rolunk"')
        ->toContain('<link rel="alternate" hreflang="en" href="/en/about"')
        ->toContain('<link rel="alternate" hreflang="x-default" href="/rolunk"');

    $enHtml = (string) $this->visit('/en/about')->assertOk()->body;
    expect($enHtml)
        ->toContain('property="og:locale" content="en_US"')
        ->toContain('property="og:locale:alternate" content="hu_HU"')
        ->toContain('<link rel="alternate" hreflang="hu" href="/rolunk"')
        ->toContain('<link rel="alternate" hreflang="en" href="/en/about"')
        ->toContain('<link rel="alternate" hreflang="x-default" href="/rolunk"');
});

it('includes xmlns:xhtml and xhtml:link alternates in sitemap.xml only in multilingual mode', function () {
    $this->fakeMail('https://example.hu');

    // Single-language mode: no xmlns:xhtml or xhtml:link.
    $this->page('about-us', 'About us');
    $singleXml = (string) $this->visit('/sitemap.xml')->assertOk()->body;

    expect($singleXml)
        ->not->toContain('xmlns:xhtml')
        ->not->toContain('xhtml:link')->and(simplexml_load_string($singleXml))->toBeInstanceOf(SimpleXMLElement::class);

    // Multilingual mode with linkTranslations enabled.
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->linkTranslations = true;

    $pages = $this->container->get(PageRepository::class);
    $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'map-about');
    $pages->create('about', 'About', status: 'published', locale: 'en', translationGroup: 'map-about');
    $pages->create('secret', 'Secret', status: 'draft', locale: 'en');

    $xml = (string) $this->visit('/sitemap.xml')->assertOk()->body;

    expect($xml)
        ->toContain('xmlns:xhtml="http://www.w3.org/1999/xhtml"')
        ->toContain('<loc>https://example.hu/rolunk</loc>')
        ->toContain('<loc>https://example.hu/en/about</loc>')
        ->toContain('<xhtml:link rel="alternate" hreflang="hu" href="https://example.hu/rolunk"/>')
        ->toContain('<xhtml:link rel="alternate" hreflang="en" href="https://example.hu/en/about"/>')
        ->toContain('<xhtml:link rel="alternate" hreflang="x-default" href="https://example.hu/rolunk"/>')
        ->not
        ->toContain('secret')
        ->and(simplexml_load_string($xml))
        ->toBeInstanceOf(SimpleXMLElement::class);
});

it('creates a 301 redirect when a published non-default locale page is moved', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $enPage = $pages->create('old-slug', 'Old Slug', status: 'published', locale: 'en');

    $this->actingAsEditor();
    $this
        ->api()
        ->post('page', ['id' => $enPage->id, 'changes' => ['path' => 'new-slug']])
        ->assertOk();
    $this->asGuest();

    $this->visit('/en/old-slug')->assertStatus(Status::MOVED_PERMANENTLY)->assertHeaderContains('Location', '/en/new-slug');
    $this->visit('/en/old-slug', ['utm' => 'move'])->assertStatus(Status::MOVED_PERMANENTLY)->assertHeaderContains('Location', '/en/new-slug?utm=move');
    $this->visit('/en/new-slug')->assertOk();
});

// ---------------------------------------------------------------------------
// 8. Editor API & EditorStrings
// ---------------------------------------------------------------------------

it('keeps EditorStrings in editorLocale or defaultLocale even when viewing a non-default locale page', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->editorLocale = null;

    $this->actingAsEditor();

    // Viewing /en switches content locale to en, while editor UI stays in defaultLocale (hu).
    $enState = $this->editorState('/en');
    expect($enState['locale'])
        ->toBe('en')
        ->and($enState['defaultLocale'])
        ->toBe('hu')
        ->and($enState['strings']['lapis.editor.publish'])
        ->toBe('Közzététel');

    // Explicit editorLocale overrides defaultLocale regardless of the page's content locale.
    $config->editorLocale = 'en';
    $huState = $this->editorState('/');
    expect($huState['locale'])
        ->toBe('hu')
        ->and($huState['strings']['lapis.editor.publish'])
        ->toBe('Publish');

    expect($this->container->get(EditorStrings::class)->all()['lapis.editor.publish'])->toBe('Publish');
});

it('filters pages by locale and includes translation status map in GET /_lapis/api/pages', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $pages->create('rolunk', 'Rólunk', status: 'published', locale: 'hu', translationGroup: 'api-about');
    $pages->create('about', 'About', status: 'draft', locale: 'en', translationGroup: 'api-about');

    $this->actingAsEditor();

    $enList = $this->http->get('/_lapis/api/pages', ['locale' => 'en'])->assertOk()->body['items'];
    $enLocales = array_values(array_unique(array_column($enList, 'locale')));
    $enByPath = array_column($enList, null, 'path');

    expect($enLocales)
        ->toBe(['en'])
        ->and($enByPath)
        ->toHaveKey('about')
        ->not
        ->toHaveKey('rolunk')
        ->and((array) $enByPath['about']['translations'])
        ->toBe(['hu' => 'published', 'en' => 'draft']);

    $allList = $this->http->get('/_lapis/api/pages', ['locale' => 'all'])->assertOk()->body['items'];
    $allLocales = array_values(array_unique(array_column($allList, 'locale')));
    sort($allLocales);

    expect($allLocales)->toBe(['en', 'hu']);
    expect(array_column($allList, 'path'))->toContain('rolunk', 'about');

    $this->http->get('/_lapis/api/pages', ['locale' => 'zz'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('creates a draft translation sharing translation_group and copying blocks via copy_from', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $huPage = $this->container->get(LocaleContext::class)->runInLocale(
        'hu',
        fn () => $this->page('rolunk', 'Rólunk')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Magyar szöveg</p>']])->page,
    );

    $this->actingAsEditor();
    $response = $this
        ->api()
        ->post('pages', [
            'title' => 'About',
            'path' => 'about',
            'locale' => 'en',
            'copy_from' => $huPage->id,
        ])
        ->assertOk()
        ->body;

    $created = $response['page'];
    $reloadedHu = $this->container->get(PageRepository::class)->find((int) $huPage->id);
    $blocks = new BlockRepository($this->container->get(Db::class));

    expect($response['ok'])
        ->toBeTrue()
        ->and($created)
        ->toBeInstanceOf(Page::class)
        ->and($created->path)
        ->toBe('about')
        ->and($created->locale)
        ->toBe('en')
        ->and($created->status)
        ->toBe('draft')
        ->and($created->translationGroup)
        ->not
        ->toBeNull()
        ->and($reloadedHu?->translationGroup)
        ->toBe($created->translationGroup)
        ->and($blocks->value("page:{$created->id}", 'body'))
        ->toBe('<p>Magyar szöveg</p>');
});

it('links and unlinks page translations through the editor API', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $hu = $pages->create('kapcsolat', 'Kapcsolat', status: 'published', locale: 'hu');
    $en = $pages->create('get-in-touch', 'Get in touch', status: 'published', locale: 'en');

    $this->actingAsEditor();

    $linked = $this->api()->post('page/link', ['page_id' => $hu->id, 'target_id' => $en->id])->assertOk()->body;
    expect($linked['ok'])
        ->toBeTrue()
        ->and(array_keys((array) $linked['translations']))
        ->toEqualCanonicalizing(['hu', 'en']);

    $huFresh = $pages->find((int) $hu->id);
    $enFresh = $pages->find((int) $en->id);
    expect($huFresh?->translationGroup)
        ->not
        ->toBeNull()
        ->and($enFresh?->translationGroup)
        ->toBe($huFresh?->translationGroup);

    $unlinked = $this->api()->post('page/unlink', ['page_id' => $hu->id, 'target_id' => $en->id])->assertOk()->body;
    expect($unlinked['ok'])
        ->toBeTrue()
        ->and(array_keys((array) $unlinked['translations']))
        ->toBe(['hu'])
        ->and($pages->find((int) $en->id)?->translationGroup)
        ->toBeNull();
});

it('saves translated settings for a specific locale via POST /_lapis/api/settings', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];
    $config->settings = [
        ...$config->settings,
        'tagline' => new Text('Tagline', default: 'Default tagline', translatable: true),
        'phone' => new Text('Phone', default: '+36 1 000 0000', translatable: false),
    ];

    $settings = $this->container->get(Settings::class);
    $settings->save(['tagline' => 'Magyar szlogen', 'phone' => '+36 1 111 1111'], 'hu');

    $this->actingAsEditor();

    $res = $this
        ->api()
        ->post('settings', [
            'locale' => 'en',
            'values' => ['tagline' => 'English tagline', 'phone' => '+36 20 555 5555'],
        ])
        ->assertOk()
        ->body;

    expect($res['ok'])
        ->toBeTrue()
        ->and($res['values']->tagline)
        ->toBe('English tagline')
        ->and($res['values']->phone)
        ->toBe('+36 20 555 5555')
        ->and($settings->get('tagline', locale: 'hu'))
        ->toBe('Magyar szlogen')
        ->and($settings->get('tagline', locale: 'en'))
        ->toBe('English tagline')
        ->and($settings->get('phone', locale: 'hu'))
        ->toBe('+36 20 555 5555');

    $this
        ->api()
        ->post('settings', ['locale' => 'zz', 'values' => ['tagline' => 'X']])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('accepts global:{locale} and path:{locale}:{path} scopes in POST /_lapis/api/block', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $this->globals(['footer_note' => 'Magyar lábléc']);

    $this->actingAsEditor();

    $globalRes = $this
        ->api()
        ->post('block', [
            'scope' => 'global:en',
            'name' => 'footer_note',
            'type' => 'text',
            'value' => 'English footer draft',
        ])
        ->assertOk()
        ->body;

    expect($globalRes)
        ->toMatchArray(['ok' => true, 'scope' => 'global:en']);

    $this->api()->publish(['global:en'])->assertOk();

    $blocks = new BlockRepository($this->container->get(Db::class));
    expect($blocks->value('global:en', 'footer_note'))
        ->toBe('English footer draft')
        ->and($blocks->value(BlockRepository::GLOBAL, 'footer_note'))
        ->toBe('Magyar lábléc');

    // path:{locale}:{path} ensures the page record in that locale and stores on page:{id}.
    $pathRes = $this
        ->api()
        ->post('block', [
            'scope' => 'path:en:contact',
            'name' => 'title',
            'type' => 'text',
            'value' => 'Contact EN',
        ])
        ->assertOk()
        ->body;

    expect($pathRes['ok'])
        ->toBeTrue()
        ->and($pathRes['scope'])
        ->toStartWith('page:');

    $enContact = $this->container->get(PageRepository::class)->findByPath('contact', 'en');
    expect($enContact)
        ->not
        ->toBeNull()
        ->and($pathRes['scope'])
        ->toBe($enContact?->scope());

    // Unknown locale in global:{locale} is rejected.
    $this
        ->api()
        ->post('block', [
            'scope' => 'global:zz',
            'name' => 'footer_note',
            'type' => 'text',
            'value' => 'Invalid',
        ])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('queues localized IndexNow URLs for page blocks, global:{locale} blocks, and moved English pages', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $enAbout = $pages->create('about', 'About', status: 'published', locale: 'en');
    $enMoved = $pages->create('old-slug', 'Old Slug', status: 'published', locale: 'en');
    $pages->create('secret', 'Secret', status: 'draft', locale: 'en');

    putenv('ENVIRONMENT=production');
    $_ENV['ENVIRONMENT'] = 'production';
    $this->fakeMail('https://example.hu');
    $http = $this->fakeHttp();
    $seo = $this->container->get(Seo::class);
    $indexNow = new IndexNow($seo, $this->paths, $config, $http);
    $this->container->singleton(IndexNow::class, $indexNow);

    try {
        $this->actingAsEditor();

        // 1. Publishing a page:{id} block on an English page queues en/about (not about).
        $this->api()->saveBlock($enAbout->scope(), 'body', 'English about body');
        $this->api()->publish([$enAbout->scope()])->assertOk();

        expect($indexNow->queued())
            ->toBe(['https://example.hu/en/about'])
            ->not->toContain('https://example.hu/about');
        expect($indexNow->flush()?->status)->toBe(200);

        // 2. Publishing a global:en block queues public sitemap paths (excluding drafts).
        $this
            ->api()
            ->post('block', [
                'scope' => 'global:en',
                'name' => 'footer_note',
                'type' => 'text',
                'value' => 'English footer',
            ])
            ->assertOk();
        $this->api()->publish(['global:en'])->assertOk();

        $expectedPublic = array_map(
            static fn (array $entry): string => $seo->absolute('/' . ltrim($entry['path'], characters: '/')),
            $this->container->get(Sitemap::class)->entries(),
        );

        expect($indexNow->queued())
            ->toBe($expectedPublic)
            ->toContain('https://example.hu/en/about', 'https://example.hu/en/old-slug')
            ->not->toContain('https://example.hu/en/secret');
        expect($indexNow->flush()?->status)->toBe(200);

        // 3. Updating a published English page queues both new and old full URL paths.
        $this
            ->api()
            ->post('page', ['id' => $enMoved->id, 'changes' => ['path' => 'new-slug']])
            ->assertOk();

        expect($indexNow->queued())->toBe([
            'https://example.hu/en/new-slug',
            'https://example.hu/en/old-slug',
        ]);
    } finally {
        putenv('ENVIRONMENT=testing');
        $_ENV['ENVIRONMENT'] = 'testing';
    }
});

it('scopes duplicate title detection in GET /_lapis/api/seo by locale', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $pages = $this->container->get(PageRepository::class);
    $pages->create('blog', 'Blog', status: 'published', locale: 'hu');
    $pages->create('blog', 'Blog', status: 'published', locale: 'en');
    $pages->create('news-one', 'News', status: 'published', locale: 'en');
    $pages->create('news-two', 'News', status: 'published', locale: 'en');

    $this->actingAsEditor();
    $duplicates = $this->http->get('/_lapis/api/seo')->assertOk()->body['duplicateTitles'];

    expect($duplicates)
        ->toHaveCount(1)
        ->and($duplicates[0]['title'])
        ->toBe('News')
        ->and($duplicates[0]['count'])
        ->toBe(2);
});

it('preserves the locale prefix in the 404 log when a guest visits a missing localized path', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English'];

    $this->asGuest();
    $this->visit('/en/missing-page')->assertNotFound();

    $notFound = $this->container->get(Redirects::class)->notFound();

    expect(array_column($notFound, 'path'))->toContain('/en/missing-page');
});

it('duplicates a page into another locale via POST /_lapis/api/page/duplicate', function () {
    $config = $this->container->get(LapisConfig::class);
    $config->locale = 'hu';
    $config->locales = ['hu' => 'Magyar', 'en' => 'English', 'de' => 'Deutsch'];
    $config->linkTranslations = false;

    $huPage = $this->container->get(LocaleContext::class)->runInLocale(
        'hu',
        fn () => $this->page('rolunk', 'Rólunk')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Magyar szöveg</p>']])->page,
    );

    $this->actingAsEditor();

    // Keeps the same path when free in de, sets draft, translationGroup null, and copies blocks.
    $first = $this
        ->api()
        ->post('page/duplicate', ['id' => $huPage->id, 'locale' => 'de'])
        ->assertOk()
        ->body;

    $copy1 = $first['page'];
    $blocks = new BlockRepository($this->container->get(Db::class));

    expect($first['ok'])
        ->toBeTrue()
        ->and($copy1)
        ->toBeInstanceOf(Page::class)
        ->and($copy1->locale)
        ->toBe('de')
        ->and($copy1->path)
        ->toBe('rolunk')
        ->and($copy1->status)
        ->toBe('draft')
        ->and($copy1->translationGroup)
        ->toBeNull()
        ->and($blocks->value("page:{$copy1->id}", 'body'))
        ->toBe('<p>Magyar szöveg</p>');

    // Appends -2 when the path is already taken in de.
    $second = $this
        ->api()
        ->post('page/duplicate', ['id' => $huPage->id, 'locale' => 'de'])
        ->assertOk()
        ->body;

    $copy2 = $second['page'];

    expect($copy2->locale)
        ->toBe('de')
        ->and($copy2->path)
        ->toBe('rolunk-2')
        ->and($copy2->status)
        ->toBe('draft')
        ->and($copy2->translationGroup)
        ->toBeNull();

    // Rejects unknown locale with 422.
    $this
        ->api()
        ->post('page/duplicate', ['id' => $huPage->id, 'locale' => 'zz'])
        ->assertStatus(Status::UNPROCESSABLE_CONTENT);
});
