/**
 * Who else is editing this page (same address and language): a heartbeat
 * every 15 seconds while the tab is visible, a goodbye when it leaves, and a
 * badge in the toolbar while anyone else is here.
 */

import { api, h, state, t } from './core.js';
import { els } from './shell.js';

const INTERVAL = 15_000;
// This tab, so your other tabs show as "another tab" and this one not at all.
const TAB = crypto.randomUUID?.() ?? Math.random().toString(36).slice(2) + Date.now().toString(36);

let editors = [];
let timer = null;
let onChange = () => {};

/** The toolbar's badge, empty while nobody else is here; renderBar() puts it in. */
export function presenceBadge() {
    const others = editors.filter((e) => !e.you);
    const text = others.length === 0
        ? (editors.length ? t('lapis.editor.page_open_in_another_tab') : '')
        : others.length === 1
            ? t('lapis.editor.name_is_editing_page', { name: others[0].name })
            : t('lapis.editor.name_and_count_others_editing', { name: others[0].name, count: others.length - 1 });
    const names = t('lapis.editor.also_editing_page_names', { names: editors.map((e) => (e.you ? t('lapis.editor.you') : e.name)).join(', ') });

    els.presence = h('span', { class: 'lp-badge lp-badge-presence', role: 'status', title: names, 'aria-label': text, hidden: !text },
        h('span', { class: 'lp-hide-sm', 'aria-hidden': 'true' }, text),
    );

    return els.presence;
}

async function beat() {
    clearTimeout(timer);
    if (document.hidden) return;

    try {
        const result = await api('presence', { path: location.pathname, locale: state.locale ?? '', tab_id: TAB });
        if (JSON.stringify(result.editors) !== JSON.stringify(editors)) {
            editors = result.editors;
            els.presence?.replaceWith(presenceBadge());
            onChange();
        }
    } catch {
        // Best effort: a missed heartbeat only delays the badge.
    }

    timer = setTimeout(beat, INTERVAL);
}

function leave() {
    clearTimeout(timer);
    fetch(`${state.prefix}/api/presence?tab_id=${encodeURIComponent(TAB)}`, { method: 'DELETE', keepalive: true, credentials: 'same-origin', headers: { 'X-Lapis-Token': state.token, Accept: 'application/json' } }).catch(() => {});
}

/** Starts the heartbeat; changed() runs when the badge changed (the toolbar refits). */
export function initPresence(changed) {
    onChange = changed;
    document.addEventListener('visibilitychange', beat);
    addEventListener('pagehide', leave);
    addEventListener('pageshow', (e) => { if (e.persisted) beat(); });
    beat();
}
