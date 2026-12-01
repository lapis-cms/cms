/**
 * Repeatable lists (<x-repeat>): add, remove, duplicate, reorder, and item bar UI.
 */

import { blocks, initBlock, recovery, saveBlock } from './blocks.js';
import { api, h, state, t } from './core.js';
import { setStatus, shadow, toast, ui, updatePending } from './shell.js';

const repeatItems = (container) => [...container.children].filter((el) => el.hasAttribute('data-lapis-item'));
const newItemId = () => Math.random().toString(36).slice(2, 8).padEnd(6, '0');

export function renameItem(item, container, from, to) {
    const repeat = container.dataset.lapisRepeat;
    item.setAttribute('data-lapis-item', to);
    item.querySelectorAll('[data-lapis-block]').forEach((block) => {
        block.dataset.lapisBlock = block.dataset.lapisBlock.replace(`${repeat}.${from}.`, `${repeat}.${to}.`);
        block.dataset.lapisScope = container.dataset.lapisScope;
    });
}

export async function saveRepeat(container) {
    const ids = repeatItems(container).map((item) => item.dataset.lapisItem);
    setStatus(t('lapis.editor.saving'));

    try {
        const result = await api('block', { scope: container.dataset.lapisScope, name: container.dataset.lapisRepeat, type: 'repeat', value: ids });

        if (result.scope !== container.dataset.lapisScope) {
            const old = container.dataset.lapisScope;
            document.querySelectorAll(`[data-lapis-scope="${CSS.escape(old)}"]`).forEach((el) => { el.dataset.lapisScope = result.scope; });
            state.page.scope = result.scope;
            state.page.exists = true;
            if (result.scope.startsWith('page:')) state.page.id = Number(result.scope.slice(5));
        }

        container.dataset.lapisIds = JSON.stringify(ids);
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
    const items = repeatItems(item.parentElement);
    itemBar.querySelector('[data-action="up"]').disabled = items[0] === item;
    itemBar.querySelector('[data-action="down"]').disabled = items.at(-1) === item;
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
    } else if (action === 'down' && item.nextElementSibling?.hasAttribute('data-lapis-item')) {
        container.insertBefore(item.nextElementSibling, item);
        syncItemBarButtons(item);
    } else if (action === 'remove') {
        if (!confirm(t('lapis.editor.delete_item_until_publishing_discard'))) return;
        item.querySelectorAll('[data-lapis-block]').forEach((block) => {
            blocks.get(block)?.save?.cancel?.();
            recovery.failed.delete(block);
            blocks.delete(block);
        });
        item.remove();
        itemBar.hidden = true;
        currentItem = null;
        ensureEmptyRepeatButton(container);
    } else if (action === 'add' || action === 'duplicate') {
        const id = newItemId();
        const source = action === 'duplicate' ? item : container.querySelector(':scope > template[data-lapis-repeat-template]')?.content.firstElementChild;
        if (!source) return;

        const clone = source.cloneNode(true);
        renameItem(clone, container, action === 'duplicate' ? item.dataset.lapisItem : '__new__', id);
        clone.querySelectorAll('[data-lapis-draft]').forEach((el) => el.removeAttribute('data-lapis-draft'));
        item.after(clone);
        clone.querySelectorAll('[data-lapis-block]').forEach((block) => {
            initBlock(block);
            if (action === 'duplicate') { block._lapisLast = null; saveBlock(block); }
        });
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
    if (repeatItems(container).length > 0 || container.querySelector(':scope > .lp-repeat-empty')) return;
    const add = h('button', { class: 'lp-repeat-empty', type: 'button' }, t('lapis.editor.add_item'));
    add.addEventListener('click', () => {
        const template = container.querySelector(':scope > template[data-lapis-repeat-template]');
        const first = template?.content?.firstElementChild;
        if (!first) return;
        const clone = first.cloneNode(true);
        renameItem(clone, container, '__new__', newItemId());
        template.before(clone);
        clone.querySelectorAll('[data-lapis-block]').forEach(initBlock);
        add.remove();
        saveRepeat(container);
    });
    container.prepend(add);
}

export function initRepeat(container) {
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
