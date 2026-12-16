<?php

declare(strict_types=1);

use Tempest\Intl\Locale;

use function Tempest\Intl\translate_locale;

/*
 * Page-wide undo and redo in the editor (resources/editor/undo.js): the module
 * is served, the toolbar and the Help panel name the shortcuts, in both languages.
 */

it('serves the undo module with the editor', function () {
    $version = Lapis\View\EditorInjector::version($this->paths);

    $this->assertHeaderContains($this->http->get("/_lapis/editor/{$version}/undo.js")->assertOk(), 'Content-Type', 'text/javascript');
});

it('lists undo and redo in the Help panel\'s shortcuts', function () {
    $help = file_get_contents(dirname(__DIR__, levels: 2) . '/resources/editor/panels/help.js');

    expect($help)
        ->toContain("[[MOD, 'Z'], t('lapis.editor.shortcut_undo')]")
        ->toContain("[[MOD, 'Shift', 'Z'], t('lapis.editor.shortcut_redo')]");
});

it('ships the undo and redo texts in English and Hungarian', function () {
    $keys = ['undo', 'redo', 'undo_ctrl_z', 'redo_ctrl_shift_z', 'shortcut_undo', 'shortcut_redo'];

    foreach ($keys as $key) {
        foreach ([Locale::ENGLISH, Locale::HUNGARIAN] as $locale) {
            expect(translate_locale($locale, key: "lapis.editor.{$key}"))->not->toBe("lapis.editor.{$key}");
        }
    }

    expect(translate_locale(Locale::ENGLISH, key: 'lapis.editor.undid_change_to', name: 'title'))
        ->toBe('Undid the change to title')
        ->and(translate_locale(Locale::HUNGARIAN, key: 'lapis.editor.redid_change_to', name: 'title'))
        ->toBe('Újra alkalmazva: title');
});
