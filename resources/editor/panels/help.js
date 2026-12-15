/**
 * Help panel: the agency's guide for this site (sanitized on the server), a quick guide and the keyboard shortcuts.
 */

import { h, state, t } from '../core.js';
import { panelShell } from '../shell.js';

const MOD = /Mac|iPhone|iPad/.test(navigator.platform) ? '⌘' : 'Ctrl';

const SHORTCUTS = () => [
    [[MOD, 'S'], t('lapis.editor.shortcut_save')],
    [[MOD, 'Shift', 'S'], t('lapis.editor.shortcut_publish')],
    [[MOD, 'E'], t('lapis.editor.shortcut_edit')],
    [[MOD, 'B'], t('lapis.editor.shortcut_bold')],
    [[MOD, 'I'], t('lapis.editor.shortcut_italic')],
    [[MOD, 'Z'], t('lapis.editor.shortcut_undo')],
    [[MOD, 'Shift', 'Z'], t('lapis.editor.shortcut_redo')],
    [['Esc'], t('lapis.editor.shortcut_escape')],
    [['?'], t('lapis.editor.shortcut_help')],
];

export function helpPanel() {
    const keys = (combo) => h('dt', {}, ...combo.flatMap((key, i) => [i ? ' + ' : null, h('kbd', { class: 'lp-kbd' }, key)]));

    const body = h('div', { class: 'lp-help' },
        // Sanitized by the server (Lapis\View\EditorHelp).
        state.help ? h('section', {}, h('h3', {}, t('lapis.editor.help_site_guide')), h('div', { class: 'lp-help-doc', html: state.help })) : null,
        h('section', {},
            h('h3', {}, t('lapis.editor.help_quick_guide')),
            h('ol', {}, ['edit', 'autosave', 'publish'].map((k) => h('li', {}, t(`lapis.editor.help_guide_${k}`)))),
        ),
        h('section', {},
            h('h3', {}, t('lapis.editor.shortcuts')),
            h('dl', { class: 'lp-shortcuts' }, SHORTCUTS().flatMap(([combo, label]) => [keys(combo), h('dd', {}, label)])),
        ),
    );

    return panelShell(t('lapis.editor.help'), body);
}
