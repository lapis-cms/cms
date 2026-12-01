/**
 * SEO Google search preview widget and length badge shared by the SEO and Page panels.
 */

import { h, t } from '../core.js';

export function lengthBadge(label, length, min, max) {
    const ok = length >= min && length <= max;
    return h('span', { class: 'lp-len' + (ok ? '' : ' lp-len-warn') }, t('lapis.editor.label_length_characters', { label, length }), ok ? '' : ' ' + t('lapis.editor.recommended_min_max', { min, max }));
}

/** How Google would show the page (lengths are approximate: Google cuts by pixels). */
export function googlePreview(getTitle, getDescription, url) {
    const titleEl = h('span', { class: 'lp-g-title' });
    const descEl = h('span', { class: 'lp-g-desc' });
    const counts = h('span', { class: 'lp-g-counts' });
    const element = h('div', { class: 'lp-google', 'aria-label': t('lapis.editor.google_preview') },
        h('span', { class: 'lp-g-url' }, location.host + url),
        titleEl, descEl, counts);

    const update = () => {
        const title = getTitle().trim();
        const desc = getDescription().trim();
        titleEl.textContent = title.length > 60 ? title.slice(0, 58) + '…' : title || t('lapis.editor.no_title');
        descEl.textContent = desc.length > 158 ? desc.slice(0, 155) + '…' : desc || t('lapis.editor.no_description_google_picks_text');
        counts.replaceChildren(
            lengthBadge(t('lapis.editor.title'), title.length, 30, 60),
            lengthBadge(t('lapis.editor.description'), desc.length, 70, 160),
        );
    };
    update();

    return { element, update };
}
