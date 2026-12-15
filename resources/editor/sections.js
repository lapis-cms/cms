/**
 * Section lists (<x-sections>): the "Add section" button (the empty state when there
 * are none), the section picker, and adding a section from its type's template.
 * Moving, duplicating and deleting go through the item bar of repeat.js.
 */

import { h, icon, t } from './core.js';
import { initItem, initRepeat, isFull, itemAction, newItemId, renameItem, repeatItems, saveRepeat, showItemBar } from './repeat.js';
import { shadow, trapFocus, ui } from './shell.js';

const coarsePointer = matchMedia('(pointer: coarse)');
const templates = (container) => [...container.querySelectorAll(':scope > template[data-lapis-section-template]')];

/** Adds a section of a type after `after` (else at the end), saves the list and puts the cursor in it. */
function addSection(container, template, after = null) {
    if (isFull(container)) return;

    const clone = template.content.firstElementChild.cloneNode(true);
    renameItem(clone, container, '__new__', newItemId());

    const anchor = after ?? repeatItems(container).at(-1);
    if (anchor) anchor.after(clone);
    else container.prepend(clone);

    initItem(clone);
    saveRepeat(container);
    clone.scrollIntoView({ block: 'center', behavior: 'smooth' });
    // The cursor goes into the new section: its first text, else the section itself.
    const first = clone.querySelector('[contenteditable], [data-lapis-block][tabindex]') ?? clone;
    if (first === clone) clone.tabIndex = -1;
    first.focus({ preventScroll: true });
    showItemBar(clone);
}

/** The picker: a searchable list of the section types the list allows, grouped by category. */
export function openSectionPicker(container, after = null) {
    const prev = shadow.activeElement ?? document.activeElement;
    const options = templates(container).map((template) => ({
        template,
        label: template.dataset.lapisLabel ?? template.dataset.lapisSectionTemplate,
        description: template.dataset.lapisDescription ?? '',
        category: template.dataset.lapisCategory ?? '',
        icon: template.dataset.lapisIcon ?? '',
    }));
    const grouped = options.some((o) => o.category);
    const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_sections'), 'aria-label': t('lapis.editor.search_sections') });
    const list = h('div', { class: 'lp-section-list' });

    const close = (restoreFocus = true) => {
        backdrop.remove();
        document.removeEventListener('keydown', onKey, true);
        if (restoreFocus && prev?.isConnected) prev.focus({ preventScroll: true });
    };
    const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
    const pick = (option) => { close(false); addSection(container, option.template, after); };

    const optionButton = (option) => h('button', { class: 'lp-section-option', type: 'button', onclick: () => pick(option) },
        h('span', { class: 'lp-section-icon', 'aria-hidden': 'true' }, option.icon || option.label.slice(0, 1).toUpperCase()),
        h('span', { class: 'lp-section-text' },
            h('strong', {}, option.label),
            option.description ? h('span', {}, option.description) : null,
        ),
    );

    const render = () => {
        const query = search.value.trim().toLowerCase();
        const shown = options.filter((o) => `${o.label} ${o.description} ${o.category}`.toLowerCase().includes(query));
        const categories = [...new Set(shown.map((o) => o.category))];

        if (!options.length) list.replaceChildren(h('p', { class: 'lp-help' }, t('lapis.editor.no_section_types')));
        else if (!shown.length) list.replaceChildren(h('p', { class: 'lp-help' }, t('lapis.editor.no_sections_match', { query: search.value.trim() })));
        else if (!grouped) list.replaceChildren(...shown.map(optionButton));
        else list.replaceChildren(...categories.map((category) => h('section', { class: 'lp-section-group', 'aria-label': category || t('lapis.editor.other_sections') },
            h('h3', {}, category || t('lapis.editor.other_sections')),
            ...shown.filter((o) => o.category === category).map(optionButton),
        )));
    };

    search.addEventListener('input', render);
    search.addEventListener('keydown', (e) => {
        if (e.key === 'Enter') { e.preventDefault(); list.querySelector('.lp-section-option')?.click(); }
        if (e.key === 'ArrowDown') { e.preventDefault(); list.querySelector('.lp-section-option')?.focus(); }
    });
    list.addEventListener('keydown', (e) => {
        const buttons = [...list.querySelectorAll('.lp-section-option')];
        const index = buttons.indexOf(shadow.activeElement);
        if (index < 0 || !['ArrowDown', 'ArrowUp'].includes(e.key)) return;
        e.preventDefault();
        if (e.key === 'ArrowUp' && index === 0) search.focus();
        else buttons[Math.min(buttons.length - 1, index + (e.key === 'ArrowDown' ? 1 : -1))].focus();
    });
    document.addEventListener('keydown', onKey, true);

    const heading = t('lapis.editor.add_a_section');
    const modal = h('div', { class: 'lp-modal lp-modal-sm lp-section-picker', role: 'dialog', 'aria-modal': 'true', 'aria-label': heading },
        h('header', { class: 'lp-panel-head' },
            h('h2', {}, heading),
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', onclick: () => close(), title: t('lapis.editor.close'), 'aria-label': t('lapis.editor.close') }, icon('x')),
        ),
        h('div', { class: 'lp-panel-body' }, search, list),
    );
    modal.addEventListener('keydown', trapFocus(modal));
    const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(); } }, modal);

    render();
    ui.append(backdrop);
    // No keyboard popping up on a phone: there the first type gets the focus, not the search.
    (coarsePointer.matches ? list.querySelector('.lp-section-option') ?? search : search).focus();
}

/** The button under the sections; with none it is the empty state. Once the list is full it says so, disabled. */
function syncAddButton(container, button) {
    const empty = repeatItems(container).length === 0;
    const full = isFull(container);
    button.disabled = full;
    button.toggleAttribute('data-empty', empty);
    if (full) button.replaceChildren(t('lapis.editor.section_limit_reached', { max: Number(container.dataset.lapisMax) }));
    else button.replaceChildren(icon('plus'), empty ? t('lapis.editor.add_first_section') : t('lapis.editor.add_section'));
}

export function initSections(container) {
    initRepeat(container);

    const add = h('button', { class: 'lp-sections-add', type: 'button', onclick: () => openSectionPicker(container) });
    const sync = () => syncAddButton(container, add);
    new MutationObserver(sync).observe(container, { childList: true });
    sync();
    // After the list, not in it: the site's styles for the list's children stay as they are.
    container.after(add);

    container.addEventListener('lapis:add-section', (e) => openSectionPicker(container, e.detail.after));
    // The card of a section whose type is gone: its own button removes it.
    container.addEventListener('click', (e) => {
        const item = e.target.closest?.('[data-lapis-remove-section]')?.closest('[data-lapis-item]');
        if (!item || item.parentElement !== container) return;
        showItemBar(item);
        itemAction('remove');
    });
}
