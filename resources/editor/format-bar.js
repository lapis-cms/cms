/**
 * Floating rich-text formatting toolbar attached inside the editor shadow root.
 */

import { fetchPages, field, h, isSafeHref, t } from './core.js';
import { els, shadow, toast, trapFocus, ui } from './shell.js';

let formatBar = null;
let formatTarget = null;
let linkPopover = null;
let closeLinkPopover = null;

function activeSelection() {
    return formatTarget && shadow.contains(formatTarget) && typeof shadow.getSelection === 'function'
        ? shadow.getSelection()
        : window.getSelection();
}

function closestAnchor(node, root) {
    let el = node?.nodeType === Node.ELEMENT_NODE ? node : node?.parentElement;
    while (el && el !== root) {
        if (el.tagName === 'A') return el;
        el = el.parentElement;
    }
    return null;
}

function findAnchorForRange(range, root) {
    if (!range) return null;
    const fromCommon = closestAnchor(range.commonAncestorContainer, root);
    if (fromCommon) return fromCommon;
    const fromStart = closestAnchor(range.startContainer, root);
    if (fromStart && fromStart === closestAnchor(range.endContainer, root)) return fromStart;
    return null;
}

function applyAnchorAttrs(anchor, href, openInNewTab) {
    anchor.setAttribute('href', href);
    if (openInNewTab) {
        anchor.setAttribute('target', '_blank');
        anchor.setAttribute('rel', 'noopener noreferrer');
    } else {
        anchor.removeAttribute('target');
        anchor.removeAttribute('rel');
    }
}

function openLinkPopover() {
    if (linkPopover) {
        closeLinkPopover?.({ restoreFocus: true });
        return;
    }

    const target = formatTarget;
    if (!target) return;

    const selection = activeSelection();
    const rawRange = selection?.rangeCount ? selection.getRangeAt(0).cloneRange() : null;
    const savedRange = rawRange && target.contains(rawRange.commonAncestorContainer) ? rawRange : null;
    const existingAnchor = findAnchorForRange(savedRange, target) ?? closestAnchor(selection?.anchorNode, target);
    const currentHref = existingAnchor?.getAttribute('href') ?? '';

    const urlInput = h('input', {
        class: 'lp-input',
        type: 'text',
        value: currentHref,
        placeholder: t('lapis.editor.page_https'),
        autocomplete: 'off',
        spellcheck: 'false',
    });
    const newTab = h('input', {
        type: 'checkbox',
        checked: existingAnchor?.getAttribute('target') === '_blank',
    });
    const pageList = h('div', {
        class: 'lp-link-pages',
        role: 'listbox',
        'aria-label': t('lapis.editor.pages'),
    });

    let allPages = null;
    let visiblePages = [];
    let activeIndex = -1;
    let userTyped = false;
    let closed = false;

    const anchorRect = () => {
        if (savedRange) {
            const rect = savedRange.getBoundingClientRect();
            if (rect.width > 0 || rect.height > 0) return rect;
        }
        if (existingAnchor) {
            const rect = existingAnchor.getBoundingClientRect();
            if (rect.width > 0 || rect.height > 0) return rect;
        }
        return formatBar?.getBoundingClientRect() ?? target.getBoundingClientRect();
    };

    const positionPopover = () => {
        if (closed) return;
        const rect = anchorRect();
        const popHeight = pop.offsetHeight;
        const drawerHeight = els.bar?.offsetHeight ?? 48;
        const maxTop = Math.max(8, innerHeight - drawerHeight - popHeight - 8);
        const below = rect.bottom + 8;
        const above = rect.top - popHeight - 8;
        const top = below <= maxTop ? below : (above >= 8 ? above : maxTop);
        pop.style.top = top + 'px';
        pop.style.left = Math.max(8, Math.min(rect.left, innerWidth - pop.offsetWidth - 8)) + 'px';
    };

    const restoreSelection = () => {
        formatTarget = target;
        target.focus({ preventScroll: true });
        if (savedRange) {
            const sel = activeSelection();
            if (sel) {
                sel.removeAllRanges();
                sel.addRange(savedRange);
            }
        }
    };

    const outside = (e) => {
        if (!e.composedPath().includes(pop)) close({ restoreFocus: false });
    };

    const close = ({ restoreFocus = true } = {}) => {
        if (closed) return;
        closed = true;
        pop.remove();
        linkPopover = null;
        closeLinkPopover = null;
        document.removeEventListener('mousedown', outside, true);
        if (restoreFocus) {
            restoreSelection();
            if (formatBar) {
                formatBar.hidden = false;
                positionFormatBar();
            }
        }
    };

    const removeLink = () => {
        close({ restoreFocus: true });
        const sel = activeSelection();
        if (existingAnchor && target.contains(existingAnchor)) {
            if (sel) {
                const range = document.createRange();
                range.selectNodeContents(existingAnchor);
                sel.removeAllRanges();
                sel.addRange(range);
            }
            document.execCommand('unlink', false, null);
            if (existingAnchor.isConnected) {
                existingAnchor.replaceWith(...existingAnchor.childNodes);
            }
        } else {
            document.execCommand('unlink', false, null);
        }
        target.dispatchEvent(new Event('input', { bubbles: true }));
        positionFormatBar();
    };

    const applyLink = (rawHref, openInNewTab, fallbackText = '') => {
        const trimmed = String(rawHref ?? '').trim();
        if (trimmed === '') {
            if (existingAnchor) removeLink();
            else close({ restoreFocus: true });
            return;
        }
        if (!isSafeHref(trimmed)) {
            toast(t('lapis.data.invalid_value'), 'error');
            urlInput.focus();
            return;
        }

        close({ restoreFocus: true });

        if (existingAnchor && target.contains(existingAnchor)) {
            applyAnchorAttrs(existingAnchor, trimmed, openInNewTab);
            target.dispatchEvent(new Event('input', { bubbles: true }));
            positionFormatBar();
            return;
        }

        const sel = activeSelection();
        const range = sel?.rangeCount ? sel.getRangeAt(0) : null;

        if (!range || range.collapsed) {
            const linkEl = document.createElement('a');
            applyAnchorAttrs(linkEl, trimmed, openInNewTab);
            linkEl.textContent = fallbackText || trimmed;
            if (range && target.contains(range.commonAncestorContainer)) {
                range.insertNode(linkEl);
                const after = document.createRange();
                after.setStartAfter(linkEl);
                after.collapse(true);
                sel.removeAllRanges();
                sel.addRange(after);
            } else {
                target.append(linkEl);
            }
            target.dispatchEvent(new Event('input', { bubbles: true }));
            positionFormatBar();
            return;
        }

        document.execCommand('createLink', false, trimmed);

        const updatedSel = activeSelection();
        const updatedRange = updatedSel?.rangeCount ? updatedSel.getRangeAt(0) : null;
        const anchors = new Set();
        const startA = closestAnchor(updatedSel?.anchorNode, target);
        const endA = closestAnchor(updatedSel?.focusNode, target);
        if (startA) anchors.add(startA);
        if (endA) anchors.add(endA);
        if (updatedRange) {
            const root = updatedRange.commonAncestorContainer.nodeType === Node.ELEMENT_NODE
                ? updatedRange.commonAncestorContainer
                : updatedRange.commonAncestorContainer.parentElement;
            root?.querySelectorAll?.('a').forEach((a) => {
                if (target.contains(a) && updatedRange.intersectsNode(a)) anchors.add(a);
            });
        }
        anchors.forEach((a) => applyAnchorAttrs(a, trimmed, openInNewTab));

        target.dispatchEvent(new Event('input', { bubbles: true }));
        positionFormatBar();
    };

    const syncActiveOption = () => {
        const items = pageList.querySelectorAll('.lp-link-page');
        items.forEach((btn, idx) => {
            const selected = idx === activeIndex;
            btn.setAttribute('aria-selected', selected ? 'true' : 'false');
            if (selected) btn.scrollIntoView({ block: 'nearest' });
        });
    };

    const renderPages = () => {
        if (allPages === null) {
            pageList.hidden = false;
            pageList.replaceChildren(h('p', { class: 'lp-help lp-link-pages-empty' }, t('lapis.editor.loading')));
            return;
        }

        const query = userTyped ? urlInput.value.trim().toLowerCase() : '';
        if (query !== '' && /^(https?:|mailto:|tel:|#)/i.test(query)) {
            visiblePages = [];
            activeIndex = -1;
            pageList.hidden = true;
            positionPopover();
            return;
        }

        pageList.hidden = false;
        visiblePages = allPages.filter((p) => {
            if (p.endpoint) return false;
            if (!query) return true;
            return (p.title ?? '').toLowerCase().includes(query) || (p.url ?? '').toLowerCase().includes(query);
        });
        activeIndex = -1;

        if (!visiblePages.length) {
            pageList.replaceChildren(h('p', { class: 'lp-help lp-link-pages-empty' }, t('lapis.editor.no_results')));
            positionPopover();
            return;
        }

        pageList.replaceChildren(...visiblePages.map((p) => h('button', {
            class: 'lp-link-page',
            type: 'button',
            role: 'option',
            'aria-selected': 'false',
            'aria-current': currentHref && p.url === currentHref ? 'true' : null,
            onclick: () => {
                urlInput.value = p.url;
                applyLink(p.url, newTab.checked, p.title || p.url);
            },
        },
            h('strong', {}, p.title || t('lapis.editor.no_title')),
            h('small', {}, p.url),
        )));
        positionPopover();
    };

    urlInput.addEventListener('input', () => {
        userTyped = true;
        renderPages();
    });

    urlInput.addEventListener('keydown', (e) => {
        if (e.key === 'ArrowDown' && visiblePages.length) {
            e.preventDefault();
            activeIndex = (activeIndex + 1) % visiblePages.length;
            syncActiveOption();
        } else if (e.key === 'ArrowUp' && visiblePages.length) {
            e.preventDefault();
            activeIndex = activeIndex <= 0 ? visiblePages.length - 1 : activeIndex - 1;
            syncActiveOption();
        } else if (e.key === 'Enter' && activeIndex >= 0 && visiblePages[activeIndex]) {
            e.preventDefault();
            const chosen = visiblePages[activeIndex];
            urlInput.value = chosen.url;
            applyLink(chosen.url, newTab.checked, chosen.title || chosen.url);
        }
    });

    const submit = (e) => {
        e.preventDefault();
        applyLink(urlInput.value, newTab.checked);
    };

    const pop = h('form', {
        class: 'lp-popover lp-link-popover',
        role: 'dialog',
        'aria-label': t('lapis.editor.link'),
        onsubmit: submit,
        onkeydown: (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                e.stopPropagation();
                close({ restoreFocus: true });
            }
        },
    },
        field(t('lapis.editor.target'), urlInput),
        pageList,
        h('label', { class: 'lp-check' }, newTab, t('lapis.editor.open_in_new_tab')),
        h('div', { class: 'lp-actions' },
            existingAnchor ? h('button', {
                class: 'lp-btn lp-btn-secondary lp-btn-danger',
                type: 'button',
                style: 'margin-right:auto',
                onclick: removeLink,
            }, t('lapis.editor.remove_link')) : null,
            h('button', {
                class: 'lp-btn lp-btn-secondary',
                type: 'button',
                onclick: () => close({ restoreFocus: true }),
            }, t('lapis.editor.cancel')),
            h('button', {
                class: 'lp-btn lp-btn-primary',
                type: 'submit',
            }, t('lapis.editor.apply')),
        ),
    );

    pop.addEventListener('keydown', trapFocus(pop));
    linkPopover = pop;
    closeLinkPopover = close;

    ui.append(pop);
    renderPages();
    positionPopover();
    urlInput.focus();
    if (currentHref) urlInput.select();

    setTimeout(() => {
        if (!closed) document.addEventListener('mousedown', outside, true);
    });

    fetchPages()
        .then((items) => {
            allPages = items;
            if (!closed) renderPages();
        })
        .catch(() => {
            allPages = [];
            if (!closed) renderPages();
        });
}

function scheduleHideFormatBar() {
    setTimeout(() => {
        const focused = shadow.activeElement ?? document.activeElement;
        if (focused !== formatTarget && !formatBar?.contains(focused) && !linkPopover?.contains(focused) && formatBar) {
            closeLinkPopover?.({ restoreFocus: false });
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
            button('Link', t('lapis.editor.link'), openLinkPopover),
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
        closeLinkPopover?.({ restoreFocus: false });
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
    if (!path.includes(formatBar) && !path.includes(formatTarget) && !path.includes(linkPopover)) {
        closeLinkPopover?.({ restoreFocus: false });
        formatBar.hidden = true;
        formatTarget = null;
    }
}, true);

addEventListener('scroll', positionFormatBar, { passive: true, capture: true });
shadow.addEventListener('scroll', positionFormatBar, { passive: true, capture: true });
addEventListener('resize', positionFormatBar);
