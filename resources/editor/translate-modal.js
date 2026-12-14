/**
 * Create Translation modal dialog.
 */

import { api, field, h, icon, isStaticPage, localePrefix, slugify, state, t } from './core.js';
import { autofocus, shadow, toast, trapFocus, ui } from './shell.js';

export function openCreateTranslationModal({ targetLocale, sourcePage = state.page, onCreated = null }) {
    const prev = shadow.activeElement ?? document.activeElement;
    const targetName = state.locales?.[targetLocale] ?? targetLocale.toUpperCase();
    const sourceLocale = sourcePage?.locale || state.locale;
    const sourceName = state.locales?.[sourceLocale] ?? sourceLocale.toUpperCase();
    const isStatic = sourcePage === state.page ? isStaticPage() : Boolean(sourcePage?.static);

    const heading = t('lapis.editor.create_translation_lang', { language: targetName });
    const title = h('input', {
        class: 'lp-input',
        placeholder: sourcePage?.title || t('lapis.editor.e_g_about_us'),
    });
    const path = h('input', {
        class: 'lp-input',
        value: isStatic ? (sourcePage?.path ?? '') : '',
        placeholder: sourcePage?.path || t('lapis.editor.about_us'),
        disabled: isStatic,
    });
    let pathTouched = isStatic;

    if (!isStatic) {
        title.addEventListener('input', () => {
            if (!pathTouched) path.value = slugify(title.value);
        });
        path.addEventListener('input', () => {
            pathTouched = true;
        });
    }

    const copyBlocks = h('input', { type: 'checkbox', checked: true });
    let submitting = false;
    let createBtn = null;

    const close = (restoreFocus = true) => {
        backdrop.remove();
        document.removeEventListener('keydown', onKey, true);
        if (restoreFocus && prev?.isConnected) prev.focus({ preventScroll: true });
    };

    const onKey = (e) => {
        if (e.key === 'Escape') {
            e.stopPropagation();
            close(true);
        }
    };
    document.addEventListener('keydown', onKey, true);

    const submit = async () => {
        if (submitting) return;
        submitting = true;
        if (createBtn) createBtn.disabled = true;

        try {
            const result = await api('pages', {
                title: title.value.trim(),
                path: isStatic ? (sourcePage?.path ?? '') : path.value,
                type: sourcePage?.type || 'page',
                locale: targetLocale,
                translation_group: sourcePage?.translationGroup ?? null,
                source_page_id: sourcePage?.id ?? null,
                copy_from: copyBlocks.checked ? (sourcePage?.id ?? null) : null,
            });
            close(false);
            await onCreated?.(result.page);
            location.href = result.page.url;
        } catch (error) {
            toast(error.message, 'error');
            submitting = false;
            if (createBtn) createBtn.disabled = false;
        }
    };

    const onEnter = (e) => {
        if (e.key === 'Enter') {
            e.preventDefault();
            submit();
        }
    };
    title.addEventListener('keydown', onEnter);
    path.addEventListener('keydown', onEnter);

    createBtn = h('button', { class: 'lp-btn lp-btn-primary', type: 'button', onclick: submit }, t('lapis.editor.create'));

    const modal = h('div', { class: 'lp-modal lp-modal-sm', role: 'dialog', 'aria-modal': 'true', 'aria-label': heading },
        h('header', { class: 'lp-panel-head' },
            h('h2', {}, heading),
            h('span', { class: 'lp-locale-tag' }, targetLocale.toUpperCase()),
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', onclick: () => close(true), title: t('lapis.editor.close'), 'aria-label': t('lapis.editor.close') }, icon('x')),
        ),
        h('div', { class: 'lp-panel-body' },
            field(t('lapis.editor.title'), title),
            field(t('lapis.editor.path'), h('div', { class: 'lp-input-prefix' }, h('span', {}, localePrefix(targetLocale)), path)),
            h('label', { class: 'lp-check' }, copyBlocks, t('lapis.editor.copy_blocks_from_locale', { language: sourceName, code: sourceLocale.toUpperCase() })),
            h('p', { class: 'lp-help' }, t('lapis.editor.translation_stays_hidden_until')),
        ),
        h('footer', { class: 'lp-panel-foot' },
            h('span', { class: 'lp-spacer' }),
            h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => close(true) }, t('lapis.editor.cancel')),
            createBtn,
        ),
    );

    modal.addEventListener('keydown', trapFocus(modal));
    const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(true); } }, modal);

    ui.append(backdrop);
    autofocus(modal);
}
