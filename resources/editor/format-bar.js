/**
 * Floating rich-text formatting toolbar attached inside the editor shadow root.
 */

import { h, isSafeHref, t } from './core.js';
import { els, shadow, toast, ui } from './shell.js';

let formatBar = null;
let formatTarget = null;

function activeSelection() {
    return formatTarget && shadow.contains(formatTarget) && typeof shadow.getSelection === 'function'
        ? shadow.getSelection()
        : window.getSelection();
}

function scheduleHideFormatBar() {
    setTimeout(() => {
        const focused = shadow.activeElement ?? document.activeElement;
        if (focused !== formatTarget && !formatBar?.contains(focused) && formatBar) {
            formatBar.hidden = true;
            formatTarget = null;
        }
    }, 150);
}

export function showFormatBar(el) {
    formatTarget = el;

    if (!formatBar) {
        const cmd = (command, value = null) => () => {
            document.execCommand(command, false, value);
            formatTarget?.dispatchEvent(new Event('input'));
            positionFormatBar();
        };

        const block = (tag) => () => {
            const current = document.queryCommandValue('formatBlock').toLowerCase();
            document.execCommand('formatBlock', false, current === tag ? 'p' : tag);
            formatTarget?.dispatchEvent(new Event('input'));
        };

        const link = async () => {
            const selection = activeSelection();
            const range = selection?.rangeCount ? selection.getRangeAt(0).cloneRange() : null;
            const anchor = selection?.anchorNode?.parentElement?.closest('a');
            const href = prompt(t('lapis.editor.link_leave_empty_remove'), anchor?.getAttribute('href') ?? 'https://');

            if (range && selection) { selection.removeAllRanges(); selection.addRange(range); }
            if (href === null) return;
            const trimmed = href.trim();
            if (trimmed !== '' && !isSafeHref(trimmed)) {
                toast(t('lapis.common.invalid_value'), 'error');
                return;
            }
            document.execCommand(trimmed === '' ? 'unlink' : 'createLink', false, trimmed);
            formatTarget?.dispatchEvent(new Event('input'));
        };

        const button = (label, title, handler, style = '') => h('button', {
            class: 'lp-btn',
            type: 'button',
            title,
            'aria-label': title,
            style,
            onmousedown: (e) => e.preventDefault(),
            onclick: handler,
        }, label);

        formatBar = h('div', { class: 'lp-format lp-format-text', role: 'toolbar', 'aria-label': t('lapis.editor.formatting') },
            button('B', t('lapis.editor.bold_ctrl_b'), cmd('bold'), 'font-weight:700'),
            button('I', t('lapis.editor.italic_ctrl_i'), cmd('italic'), 'font-style:italic'),
            button('Link', t('lapis.editor.link'), link),
            h('span', { class: 'lp-sep' }),
            button('H2', t('lapis.editor.heading'), block('h2')),
            button('H3', t('lapis.editor.subheading'), block('h3')),
            button('•', t('lapis.editor.bulleted_list'), cmd('insertUnorderedList')),
            button('1.', t('lapis.editor.numbered_list'), cmd('insertOrderedList')),
            button('“', t('lapis.editor.quote'), block('blockquote')),
            h('span', { class: 'lp-sep' }),
            button('⌫', t('lapis.editor.clear_formatting'), cmd('removeFormat')),
        );
        formatBar.addEventListener('focusout', scheduleHideFormatBar);
        ui.append(formatBar);
    }

    formatBar.hidden = false;
    setFormatBarTyping(false);
    positionFormatBar();
}

export function hidePanelFormatBar() {
    if (formatBar && formatTarget && els.panel?.contains(formatTarget)) {
        formatBar.hidden = true;
        formatTarget = null;
    }
}

export function setFormatBarTyping(typing) {
    formatBar?.classList.toggle('lp-typing', typing);
}

export function positionFormatBar() {
    if (!formatBar || !formatTarget) return;
    const rect = formatTarget.getBoundingClientRect();
    if (rect.bottom < 0 || rect.top > innerHeight) {
        formatBar.style.visibility = 'hidden';
        return;
    }
    formatBar.style.visibility = '';
    const top = Math.max(56, rect.top - 10);
    const half = Math.min(formatBar.offsetWidth / 2, innerWidth / 2 - 8);
    formatBar.style.top = top + 'px';
    formatBar.style.left = Math.max(half + 8, Math.min(rect.left + rect.width / 2, innerWidth - half - 8)) + 'px';
}

document.addEventListener('keydown', (e) => {
    if (!formatBar || formatBar.hidden || !formatTarget || !e.composedPath().includes(formatTarget)) return;
    if (e.ctrlKey || e.metaKey || e.altKey || ['Shift', 'Control', 'Meta', 'Alt', 'Escape', 'Tab'].includes(e.key)) return;
    setFormatBarTyping(true);
});
document.addEventListener('mousemove', () => setFormatBarTyping(false), { passive: true });
document.addEventListener('selectionchange', () => { if (activeSelection()?.isCollapsed === false) setFormatBarTyping(false); });

document.addEventListener('focusout', (e) => {
    if (!formatTarget || !e.composedPath().includes(formatTarget)) return;
    scheduleHideFormatBar();
});

document.addEventListener('mousedown', (e) => {
    if (!formatBar || formatBar.hidden) return;
    const path = e.composedPath();
    if (!path.includes(formatBar) && !path.includes(formatTarget)) {
        formatBar.hidden = true;
        formatTarget = null;
    }
}, true);

addEventListener('scroll', positionFormatBar, { passive: true, capture: true });
shadow.addEventListener('scroll', positionFormatBar, { passive: true, capture: true });
addEventListener('resize', positionFormatBar);
