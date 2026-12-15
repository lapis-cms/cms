/**
 * Editor help outside the panel: the `?` shortcut, the once-only first-login tip and the
 * `help="…"` hint (data-lapis-help) shown next to the block or list being edited.
 */

import { h, icon, state, store, t } from './core.js';
import { dismissTip, tip, togglePanel, ui } from './shell.js';

const TYPING = 'input, textarea, select, [contenteditable], [role="textbox"]';

/** The focused element is something you type into (also inside a shadow root). */
const typing = (e) => e.composedPath().some((el) => el.matches?.(TYPING) && el.getAttribute?.('contenteditable') !== 'false');

document.addEventListener('keydown', (e) => {
    if (e.key !== '?' || e.ctrlKey || e.metaKey || e.altKey || typing(e)) return;
    e.preventDefault();
    togglePanel('help');
});

if (state.editMode && !store.get().tipSeen) {
    const done = () => store.set({ tipSeen: true });
    tip(t('lapis.editor.tip_welcome'), [
        { label: t('lapis.editor.help'), run: () => togglePanel('help') },
        { label: t('lapis.editor.tip_dismiss') },
    ], done);
}

let hint = null;
let hinted = null;

function hideHint() {
    hint?.remove();
    hint = null;
    hinted?.removeAttribute('aria-description');
    hinted = null;
}

function showHint(e) {
    const el = e.target.closest?.('[data-lapis-help]');
    if (!el) return hideHint();
    if (el === hinted) return;
    hideHint();

    hinted = el;
    el.setAttribute('aria-description', el.dataset.lapisHelp);
    hint = h('div', { class: 'lp-hint', role: 'note' }, icon('info'), h('span', {}, el.dataset.lapisHelp));
    ui.append(hint);

    const rect = el.getBoundingClientRect();
    const below = rect.bottom + 8 + hint.offsetHeight < innerHeight - 64;
    hint.style.top = Math.max(56, below ? rect.bottom + 8 : rect.top - hint.offsetHeight - 8) + 'px';
    hint.style.left = Math.max(8, Math.min(rect.left, innerWidth - hint.offsetWidth - 8)) + 'px';
}

if (state.editMode) {
    document.addEventListener('focusin', (e) => {
        if (e.target.closest?.('[data-lapis-block], [data-lapis-repeat]')) dismissTip();
        showHint(e);
    });
    document.addEventListener('click', showHint);
    document.addEventListener('focusout', (e) => { if (!e.relatedTarget?.closest?.('[data-lapis-help]')) hideHint(); });
    document.addEventListener('keydown', (e) => { if (e.key === 'Escape') hideHint(); });
    addEventListener('scroll', hideHint, { passive: true, capture: true });
}

