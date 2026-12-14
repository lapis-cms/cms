/**
 * Global settings (and PHP-declared plugin settings panels).
 */

import { settingControl } from '../controls.js';
import { api, field, h, isMultilingual, state, t } from '../core.js';
import { closePanel, panelShell, toast } from '../shell.js';

export function settingsPanel({ keys = null, title = null } = {}) {
    const multi = isMultilingual();
    const localeName = state.locales?.[state.locale] ?? state.locale;
    const localeTag = () => h('span', {
        class: 'lp-locale-tag',
        title: t('lapis.editor.translated_for_locale', { language: localeName }),
    }, state.locale.toUpperCase());

    const { values } = state.settings;
    const fields = keys ? Object.fromEntries(keys.filter((key) => key in state.settings.fields).map((key) => [key, state.settings.fields[key]])) : state.settings.fields;
    const controls = {};
    const groups = {};

    for (const [key, def] of Object.entries(fields)) {
        (groups[def.group] ??= []).push([key, def]);
    }

    const body = [];

    if (!keys && !Object.keys(fields).length) {
        body.push(h('div', { class: 'lp-callout' }, t('lapis.editor.no_settings_add_them_in'), ' ', h('code', {}, 'lapis.config.php'), ' (', h('code', {}, "settings: ['site_name' => new Text('Site name')]"), ').'));
    }

    for (const [group, entries] of Object.entries(groups)) {
        if (!keys) body.push(h('div', { class: 'lp-group-title' }, group));

        for (const [key, def] of entries) {
            const control = settingControl(def, values[key] ?? def.default);
            controls[key] = control;
            const translatable = multi && def.translatable === true;
            if (def.type === 'toggle') {
                if (translatable) control.element.append(localeTag());
                body.push(h('div', { class: 'lp-field' }, control.element, def.help ? h('p', { class: 'lp-help' }, def.help) : null));
            } else {
                const label = translatable ? [def.label, localeTag()] : def.label;
                body.push(field(label, control.element, def.help));
            }
        }
    }

    const save = async () => {
        const payload = {};
        for (const [key, control] of Object.entries(controls)) payload[key] = control.value;

        try {
            const result = await api('settings', multi ? { values: payload, locale: state.locale } : { values: payload });
            state.settings.values = result.values;
            toast(t('lapis.editor.settings_saved_sentence'));
            location.reload();
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    return panelShell(title ?? t('lapis.editor.global_settings'), body, [
        h('span', { class: 'lp-help', style: 'margin-right:auto' }, t('lapis.editor.settings_go_live_as_soon')),
        h('button', { class: 'lp-btn lp-btn-secondary', onclick: closePanel }, t('lapis.editor.cancel')),
        h('button', { class: 'lp-btn lp-btn-primary', onclick: save, disabled: !Object.keys(fields).length }, t('lapis.editor.save')),
    ], t('lapis.editor.on_every_page'));
}
