/**
 * Repeatable lists (<x-repeat>) and section lists (<x-sections>, see sections.js):
 * add, remove, duplicate, reorder, and the item bar UI they share.
 */

import { blocks, initBlock, recovery, saveBlock } from './blocks.js';
import { api, h, state, t } from './core.js';
import { setStatus, shadow, toast, ui, updatePending } from './shell.js';
import { remember } from './undo.js';

export const repeatItems = (container) => [...container.children].filter((el) => el.hasAttribute('data-lapis-item'));
export const newItemId = () => Math.random().toString(36).slice(2, 8).padEnd(6, '0');
export const isSections = (container) => container?.dataset.lapisSections !== undefined;
export const isFull = (container) => container?.dataset.lapisMax !== undefined && repeatItems(container).length >= Number(container.dataset.lapisMax);
const listName = (container) => container.dataset.lapisRepeat ?? container.dataset.lapisSections;

/** A list's value: the item ids, or for sections {id, type} in order. */
const listValue = (container) => repeatItems(container).map((item) => (isSections(container)
    ? { id: item.dataset.lapisItem, type: item.dataset.lapisSection }
    : item.dataset.lapisItem));

/** Gives a copied item its own id: its blocks, the lists inside it (a repeat in a section) and their templates. */
export function renameItem(item, container, from, to) {
    const [old, now] = [`${listName(container)}.${from}.`, `${listName(container)}.${to}.`];
    const scope = container.dataset.lapisScope;
    const rename = (root) => {
        root.querySelectorAll('[data-lapis-block]').forEach((block) => {
            if (block.dataset.lapisBlock.startsWith(old)) block.dataset.lapisBlock = now + block.dataset.lapisBlock.slice(old.length);
            block.dataset.lapisScope = scope;
        });
        root.querySelectorAll('[data-lapis-repeat]').forEach((list) => {
            if (list.dataset.lapisRepeat.startsWith(old)) list.dataset.lapisRepeat = now + list.dataset.lapisRepeat.slice(old.length);
            list.dataset.lapisScope = scope;
        });
        root.querySelectorAll('template').forEach((template) => rename(template.content));
    };

    item.setAttribute('data-lapis-item', to);
    rename(item);
}

/** Makes a copied item's blocks and inner lists editable; a duplicate saves them, being new blocks. */
export function initItem(item, duplicate = false) {
    item.querySelectorAll('[data-lapis-block]').forEach((block) => {
        initBlock(block);
        if (duplicate) { block._lapisLast = null; saveBlock(block); }
    });
    item.querySelectorAll('[data-lapis-repeat]').forEach((list) => {
        initRepeat(list);
        if (duplicate) saveRepeat(list);
    });
}

/** Every item the list has shown, by id: undoing a removal puts the same element back. */
const keepItems = (container) => {
    container._lapisItems ??= new Map();
    repeatItems(container).forEach((item) => container._lapisItems.set(item.dataset.lapisItem, item));
};

/** Takes an item off the page: its blocks stop saving. */
function dropItem(item) {
    item.querySelectorAll('[data-lapis-block]').forEach((block) => {
        blocks.get(block)?.save?.cancel?.();
        recovery.failed.delete(block);
        blocks.delete(block);
    });
    item.remove();
}

/** record: false keeps the save out of undo (undo and redo themselves). */
export async function saveRepeat(container, { record = true } = {}) {
    const value = listValue(container);
    const serialized = JSON.stringify(value);
    keepItems(container);
    setStatus(t('lapis.editor.saving'));

    try {
        const result = await api('block', { scope: container.dataset.lapisScope, name: listName(container), type: isSections(container) ? 'sections' : 'repeat', value });

        if (result.scope !== container.dataset.lapisScope) {
            const old = container.dataset.lapisScope;
            document.querySelectorAll(`[data-lapis-scope="${CSS.escape(old)}"]`).forEach((el) => { el.dataset.lapisScope = result.scope; });
            state.page.scope = result.scope;
            state.page.exists = true;
            if (result.scope.startsWith('page:')) state.page.id = Number(result.scope.slice(5));
        }

        if (record && container._lapisLast !== serialized) remember(container, container._lapisLast, serialized);
        container._lapisLast = serialized;
        if (!isSections(container)) container.dataset.lapisIds = serialized;
        container.setAttribute('data-lapis-draft', '');
        updatePending(result.pending);
        setStatus(t('lapis.editor.draft_saved'));
    } catch (error) {
        setStatus(t('lapis.editor.save_failed'), true);
        toast(error.message, 'error');
    }
}

let itemBar = null;
let currentItem = null;
let hideItemBarTimer = null;

function syncItemBarButtons(item) {
    if (!itemBar || !item?.parentElement) return;
    const container = item.parentElement;
    const items = repeatItems(container);
    const sections = isSections(container);
    const label = (action, key) => {
        const button = itemBar.querySelector(`[data-action="${action}"]`);
        button.title = t(key);
        button.setAttribute('aria-label', t(key));
        return button;
    };

    itemBar.querySelector('[data-action="up"]').disabled = items[0] === item;
    itemBar.querySelector('[data-action="down"]').disabled = items.at(-1) === item;
    label('add', sections ? 'lapis.editor.add_section_below' : 'lapis.editor.new_item_after_one').disabled = isFull(container);
    label('duplicate', sections ? 'lapis.editor.duplicate_section' : 'lapis.editor.duplicate_item').disabled = isFull(container) || item.hasAttribute('data-lapis-missing');
    label('remove', sections ? 'lapis.editor.delete_section' : 'lapis.editor.delete_item');
    itemBar.setAttribute('aria-label', sections ? t('lapis.editor.section_named', { name: item.dataset.lapisLabel ?? '' }) : t('lapis.editor.item'));
    itemBar.querySelector('.lp-item-badge').hidden = !sections;
    itemBar.querySelector('.lp-item-badge').textContent = item.dataset.lapisLabel ?? '';
}

function scheduleHideItemBar(container) {
    clearTimeout(hideItemBarTimer);
    hideItemBarTimer = setTimeout(() => {
        const focused = shadow.activeElement ?? document.activeElement;
        if (focused && (container?.contains(focused) || itemBar?.contains(focused))) return;
        if (itemBar) itemBar.hidden = true;
    }, 200);
}

export function itemAction(action) {
    const item = currentItem;
    const container = item?.parentElement;
    if (!item || !container) return;

    if (action === 'up' && item.previousElementSibling?.hasAttribute('data-lapis-item')) {
        container.insertBefore(item, item.previousElementSibling);
        syncItemBarButtons(item);
        if (isSections(container)) item.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } else if (action === 'down' && item.nextElementSibling?.hasAttribute('data-lapis-item')) {
        container.insertBefore(item.nextElementSibling, item);
        syncItemBarButtons(item);
        if (isSections(container)) item.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } else if (action === 'remove') {
        if (!confirm(t(isSections(container) ? 'lapis.editor.delete_section_until_publishing_discard' : 'lapis.editor.delete_item_until_publishing_discard'))) return;
        dropItem(item);
        itemBar.hidden = true;
        currentItem = null;
        ensureEmptyRepeatButton(container);
    } else if (action === 'add' && isSections(container)) {
        // A section's type is chosen first: sections.js opens the picker.
        container.dispatchEvent(new CustomEvent('lapis:add-section', { detail: { after: item } }));
        return;
    } else if (action === 'add' || action === 'duplicate') {
        if (isFull(container)) return;
        const id = newItemId();
        const source = action === 'duplicate' ? item : container.querySelector(':scope > template[data-lapis-repeat-template]')?.content.firstElementChild;
        if (!source) return;

        const clone = source.cloneNode(true);
        renameItem(clone, container, action === 'duplicate' ? item.dataset.lapisItem : '__new__', id);
        clone.querySelectorAll('[data-lapis-draft]').forEach((el) => el.removeAttribute('data-lapis-draft'));
        item.after(clone);
        initItem(clone, action === 'duplicate');
        showItemBar(clone);
        (clone.querySelector('[data-lapis-type="text"], [data-lapis-type="richtext"]') ?? clone).focus?.();
    } else {
        return;
    }

    saveRepeat(container);
    positionItemBar();
}

export function showItemBar(item) {
    clearTimeout(hideItemBarTimer);
    currentItem = item;

    if (!itemBar) {
        const button = (action, label, title) => h('button', {
            class: 'lp-btn',
            type: 'button',
            'data-action': action,
            title,
            'aria-label': title,
            onmousedown: (e) => e.preventDefault(),
            onclick: () => itemAction(action),
        }, label);

        itemBar = h('div', { class: 'lp-format lp-item-bar', role: 'toolbar', 'aria-label': t('lapis.editor.item') },
            h('span', { class: 'lp-item-badge', hidden: true }),
            button('up', '↑', t('lapis.editor.move_up')),
            button('down', '↓', t('lapis.editor.move_down')),
            h('span', { class: 'lp-sep' }),
            button('add', t('lapis.editor.new_button'), t('lapis.editor.new_item_after_one')),
            button('duplicate', t('lapis.editor.duplicate'), t('lapis.editor.duplicate_item')),
            h('span', { class: 'lp-sep' }),
            button('remove', t('lapis.editor.delete'), t('lapis.editor.delete_item')),
        );
        itemBar.addEventListener('mouseenter', () => clearTimeout(hideItemBarTimer));
        itemBar.addEventListener('mouseleave', () => { hideItemBarTimer = setTimeout(() => { itemBar.hidden = true; }, 300); });
        itemBar.addEventListener('focusout', () => scheduleHideItemBar(currentItem?.parentElement));
        ui.append(itemBar);
    }

    syncItemBarButtons(item);
    itemBar.hidden = false;
    positionItemBar();
}

export function positionItemBar() {
    if (!itemBar || !currentItem || itemBar.hidden) return;
    const rect = currentItem.getBoundingClientRect();
    if (rect.bottom < 0 || rect.top > innerHeight) {
        itemBar.style.visibility = 'hidden';
        return;
    }
    itemBar.style.visibility = '';
    const width = itemBar.offsetWidth;
    itemBar.style.top = Math.max(56, rect.top - 6) + 'px';
    itemBar.style.left = Math.max(8, Math.min(rect.right - width, innerWidth - width - 8)) + 'px';
}

export function ensureEmptyRepeatButton(container) {
    if (isSections(container) || repeatItems(container).length > 0 || container.querySelector(':scope > .lp-repeat-empty')) return;
    const add = h('button', { class: 'lp-repeat-empty', type: 'button' }, t('lapis.editor.add_item'));
    add.addEventListener('click', () => {
        const template = container.querySelector(':scope > template[data-lapis-repeat-template]');
        const first = template?.content?.firstElementChild;
        if (!first) return;
        const clone = first.cloneNode(true);
        renameItem(clone, container, '__new__', newItemId());
        template.before(clone);
        initItem(clone);
        add.remove();
        saveRepeat(container);
    });
    container.prepend(add);
}

/** Puts a list back to a saved value (undo, redo) from the items it has shown, and saves it. */
export function restoreList(container, value) {
    const items = value.map((entry) => container._lapisItems?.get(entry?.id ?? entry)).filter(Boolean);
    const marker = new Comment();
    const anchor = repeatItems(container)[0] ?? container.querySelector(':scope > template');
    if (anchor) anchor.before(marker); else container.append(marker);

    repeatItems(container).filter((item) => !items.includes(item)).forEach(dropItem);
    marker.replaceWith(...items);
    items.forEach((item) => initItem(item));

    if (items.length) container.querySelector(':scope > .lp-repeat-empty')?.remove();
    else ensureEmptyRepeatButton(container);
    if (itemBar) itemBar.hidden = true;

    return saveRepeat(container, { record: false });
}

export function initRepeat(container) {
    if (container._lapisList) return;
    container._lapisList = true;
    container._lapisLast = JSON.stringify(listValue(container));
    keepItems(container);

    const onEnter = (e) => {
        const item = e.target.closest?.('[data-lapis-item]');
        if (item && item.parentElement === container) showItemBar(item);
    };

    container.addEventListener('mouseover', onEnter);
    container.addEventListener('focusin', onEnter);
    container.addEventListener('focusout', () => scheduleHideItemBar(container));
    container.addEventListener('mouseleave', () => { hideItemBarTimer = setTimeout(() => { if (itemBar) itemBar.hidden = true; }, 300); });

    ensureEmptyRepeatButton(container);
}

addEventListener('scroll', positionItemBar, { passive: true });
addEventListener('resize', positionItemBar);
