/**
 * The dialog for a block someone else saved meanwhile (a 409 from saving it):
 * both versions side by side and two choices, nothing in between.
 */

import { h, htmlToText, state, t } from './core.js';
import { shadow, trapFocus, ui } from './shell.js';

/** A block value as a line of text: text and rich text as they read, a link or image by its label. */
function preview(value) {
    if (typeof value === 'string') return htmlToText(value).trim();
    if (value && typeof value === 'object') return value.label ?? value.alt ?? value.src ?? JSON.stringify(value);
    return '';
}

/** The server's UTC "Y-m-d H:i:s" as a local time. */
function localTime(utc) {
    const date = new Date(String(utc).replace(' ', 'T') + 'Z');
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleTimeString(state.locale, { hour: '2-digit', minute: '2-digit' });
}

/**
 * Resolves true for "Keep my version", false for "Use their version". No Escape
 * or backdrop close: leaving it undecided would leave the edit neither saved nor dropped.
 */
export function showConflict(data, mine) {
    return new Promise((resolve) => {
        const prev = shadow.activeElement ?? document.activeElement;
        const time = data.updated_at ? localTime(data.updated_at) : '';
        const message = data.updated_by && time
            ? t('lapis.editor.block_changed_by_at', { name: data.updated_by, time })
            : t('lapis.editor.block_changed_meanwhile');

        const choose = (keepMine) => {
            backdrop.remove();
            if (prev?.isConnected) prev.focus({ preventScroll: true });
            resolve(keepMine);
        };
        const version = (label, value) => h('figure', { class: 'lp-conflict-version' },
            h('figcaption', { class: 'lp-label' }, label),
            h('blockquote', {}, preview(value) || '—'),
        );
        const choice = (label, help, primary, keepMine) => h('div', { class: 'lp-conflict-choice' },
            h('button', { class: 'lp-btn ' + (primary ? 'lp-btn-primary' : 'lp-btn-secondary'), type: 'button', onclick: () => choose(keepMine) }, label),
            h('p', { class: 'lp-help' }, help),
        );

        const heading = t('lapis.editor.block_changed_title');
        const modal = h('div', { class: 'lp-modal lp-modal-sm lp-conflict', role: 'alertdialog', 'aria-modal': 'true', 'aria-label': heading, 'aria-describedby': 'lp-conflict-message' },
            h('header', { class: 'lp-panel-head' }, h('h2', {}, heading)),
            h('div', { class: 'lp-panel-body' },
                h('p', { id: 'lp-conflict-message' }, message),
                h('div', { class: 'lp-conflict-versions' },
                    version(t('lapis.editor.their_version'), data.current_value),
                    version(t('lapis.editor.your_version'), mine),
                ),
            ),
            h('footer', { class: 'lp-panel-foot lp-conflict-choices' },
                choice(t('lapis.editor.use_their_version'), t('lapis.editor.use_their_version_help'), false, false),
                choice(t('lapis.editor.keep_my_version'), t('lapis.editor.keep_my_version_help'), true, true),
            ),
        );

        modal.addEventListener('keydown', trapFocus(modal));
        const backdrop = h('div', { class: 'lp-backdrop' }, modal);
        ui.append(backdrop);
        modal.querySelector('button').focus(); // the choice that loses nothing stored
    });
}
