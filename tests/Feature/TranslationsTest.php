<?php

declare(strict_types=1);

use Lapis\View\EditorStrings;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;

use function Tempest\Intl\translate;
use function Tempest\Intl\translate_locale;

/*
 * Texts go through Tempest's translator: <name>.<locale>.yml files in
 * MessageFormat 2, found by discovery. Lapis's (lang/), the plugins' and the
 * site's (app/), the later winning. English when a text has no translation.
 */

it('ships Lapis\'s texts in English and Hungarian', function () {
    expect(translate_locale(Locale::HUNGARIAN, key: 'lapis.editor.publish'))
        ->toBe('Közzététel')
        ->and(translate_locale(Locale::ENGLISH, key: 'lapis.editor.publish'))
        ->toBe('Publish')
        ->and(translate_locale(Locale::HUNGARIAN, key: 'lapis.editor.count_drafts', count: 3))
        ->toBe('3 piszkozat');
});

it('has a plural for every count in English', function () {
    expect(translate('lapis.editor.count_pages', count: 1))
        ->toBe('1 page')
        ->and(translate('lapis.editor.count_pages', count: 2))
        ->toBe('2 pages')
        ->and(translate('lapis.editor.i_restored_count_unsaved_changes', count: 1))
        ->toBe('I restored 1 unsaved change.');
});

it('uses the locale of lapis.config.php, English when it has no texts', function () {
    $intl = $this->container->get(IntlConfig::class);

    expect($intl->currentLocale)
        ->toBe(Locale::ENGLISH)
        ->and($intl->fallbackLocale)
        ->toBe(Locale::ENGLISH)
        ->and(translate_locale(Locale::GERMAN, key: 'lapis.editor.publish'))
        ->toBe('Publish');
});

it('gives a label that is no key back as it is', function () {
    expect(translate('Opening times. Mon–Fri'))->toBe('Opening times. Mon–Fri');
});

it('loads the plugins\' texts', function () {
    expect(translate_locale(Locale::HUNGARIAN, key: 'opening_hours.title'))->toBe('Nyitvatartás');
});

it('lets the site override Lapis\'s and the plugins\' texts, and add its own', function () {
    expect(translate_locale(Locale::HUNGARIAN, key: 'lapis.auth.back_site'))
        ->toBe('Vissza a honlapra')
        ->and(translate_locale(Locale::HUNGARIAN, key: 'opening_hours.reason'))
        ->toBe('Indok')
        ->and(translate_locale(Locale::HUNGARIAN, key: 'site.welcome', name: 'Ada'))
        ->toBe('Üdv, Ada!');
});

it('has a Hungarian text for every English one', function () {
    $en = Symfony\Component\Yaml\Yaml::parseFile($this->paths->package('lang/messages.en.yml'));
    $hu = Symfony\Component\Yaml\Yaml::parseFile($this->paths->package('lang/messages.hu.yml'));

    expect(array_keys(Tempest\Support\Arr\dot($hu)))->toEqualCanonicalizing(array_keys(Tempest\Support\Arr\dot($en)));
});

it('names no placeholder {$key}: translate() takes the key as $key', function () {
    expect((string) file_get_contents($this->paths->package('lang/messages.en.yml')))->not->toContain('{$key');
});

it('gives the editor its messages in the site\'s language, without Tempest\'s own', function () {
    $intl = $this->container->get(IntlConfig::class);
    $intl->currentLocale = Locale::HUNGARIAN;

    $strings = $this->container->get(EditorStrings::class)->all();

    expect($strings['lapis.editor.publish'])
        ->toBe('Közzététel')
        ->and($strings['opening_hours.reason'])
        ->toBe('Indok')
        ->and($strings)
        ->not->toHaveKey('validation_error.is_email');
});
