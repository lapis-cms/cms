/**
 * Responsive viewport preview overlay (Mobile / Tablet / Desktop + free resize).
 */

import { flushAll } from './blocks.js';
import { h, icon, state, store, t } from './core.js';
import { closePanel, els, shadow, trapFocus, ui } from './shell.js';

const PRESETS = {
    mobile: { width: 375, height: 812, icon: 'mobile', label: 'lapis.editor.mobile' },
    tablet: { width: 768, height: 1024, icon: 'tablet', label: 'lapis.editor.tablet' },
    desktop: { width: 1280, height: 800, icon: 'desktop', label: 'lapis.editor.desktop' },
};

const MIN_WIDTH = 280;
const MAX_WIDTH = 1920;

let overlay = null;

export function isPreviewOpen() {
    return Boolean(overlay?.isConnected);
}

export function previewUrl(raw = location.href) {
    const url = new URL(raw, location.origin);
    url.searchParams.set('_lapis_preview', '1');
    return url.pathname + url.search + url.hash;
}

function displayUrl(url) {
    const clean = new URL(url.href);
    clean.searchParams.delete('_lapis_preview');
    return clean.pathname + clean.search;
}

function matchPreset(w, hVal) {
    for (const [key, def] of Object.entries(PRESETS)) {
        if (def.width === w && def.height === hVal) return { preset: key, rotated: false };
        if (def.height === w && def.width === hVal) return { preset: key, rotated: true };
    }
    return null;
}

export async function openResponsivePreview({ onBeforeOpen = null } = {}) {
    if (overlay?.isConnected) {
        overlay.focus({ preventScroll: true });
        return;
    }

    const prev = shadow.activeElement ?? document.activeElement;
    onBeforeOpen?.();
    closePanel({ restoreFocus: false });

    const saved = store.get().previewDevice;
    let activePreset = saved && Object.hasOwn(PRESETS, saved) ? saved : 'mobile';
    let rotated = false;
    let width = PRESETS[activePreset].width;
    let height = PRESETS[activePreset].height;

    const previousOverflow = document.documentElement.style.overflow;
    document.documentElement.style.overflow = 'hidden';

    const pageTitle = state.notFound ? t('lapis.editor.page_not_exist') : (state.page.title || t('lapis.editor.untitled_page'));
    const titleEl = h('strong', {}, pageTitle);
    const urlText = h('span', {}, displayUrl(new URL(location.href)));
    const sizeReadout = h('span', { class: 'lp-preview-size', 'aria-live': 'polite' }, `${width} × ${height}`);
    const presetButtons = {};

    const syncUI = () => {
        frameWrap.style.width = `${width}px`;
        frameWrap.style.height = `${height}px`;
        sizeReadout.textContent = `${width} × ${height}`;
        resizeHandle.setAttribute('aria-valuenow', String(width));
        rotateBtn.setAttribute('aria-pressed', String(rotated));
        for (const [key, btn] of Object.entries(presetButtons)) {
            btn.setAttribute('aria-pressed', String(key === activePreset));
        }
    };

    const setDimensions = (nextW, nextH) => {
        width = Math.max(MIN_WIDTH, Math.min(MAX_WIDTH, Math.round(nextW)));
        height = Math.max(MIN_WIDTH, Math.round(nextH));
        const matched = matchPreset(width, height);
        activePreset = matched ? matched.preset : null;
        if (matched) rotated = matched.rotated;
        syncUI();
    };

    const selectPreset = (key) => {
        activePreset = key;
        rotated = false;
        width = PRESETS[key].width;
        height = PRESETS[key].height;
        store.set({ previewDevice: key });
        syncUI();
    };

    const toggleRotate = () => {
        rotated = !rotated;
        [width, height] = [height, width];
        syncUI();
    };

    for (const [key, def] of Object.entries(PRESETS)) {
        presetButtons[key] = h('button', {
            class: 'lp-btn lp-preview-preset',
            type: 'button',
            'data-preset': key,
            'aria-pressed': String(key === activePreset),
            title: `${t(def.label)} (${def.width} × ${def.height})`,
            onclick: () => selectPreset(key),
        }, icon(def.icon), h('span', {}, t(def.label)));
    }

    const rotateBtn = h('button', {
        class: 'lp-btn lp-preview-rotate',
        type: 'button',
        'aria-pressed': 'false',
        title: t('lapis.editor.portrait_landscape'),
        'aria-label': t('lapis.editor.portrait_landscape'),
        onclick: toggleRotate,
    }, icon('rotate'), h('span', {}, t('lapis.editor.rotate')));

    const close = (restoreFocus = true) => {
        if (!overlay) return;
        document.removeEventListener('keydown', onKey, true);
        document.documentElement.style.overflow = previousOverflow;
        overlay.remove();
        overlay = null;
        if (restoreFocus) {
            const fallback = els.bar?.querySelector('[data-tool="preview"]:not([hidden])') ?? els.more ?? els.bar?.querySelector('.lp-brand');
            const target = prev?.isConnected ? prev : fallback;
            target?.focus?.({ preventScroll: true });
        }
    };

    const onKey = (e) => {
        if (e.key === 'Escape') {
            e.preventDefault();
            e.stopPropagation();
            close(true);
        }
    };
    document.addEventListener('keydown', onKey, true);

    const backBtn = h('button', {
        class: 'lp-btn lp-btn-primary lp-preview-close',
        type: 'button',
        title: t('lapis.editor.close_esc'),
        onclick: () => close(true),
    }, icon('back'), h('span', {}, t('lapis.editor.back_to_editing')));

    const bar = h('header', { class: 'lp-preview-bar' },
        h('div', { class: 'lp-preview-info' },
            h('span', { class: 'lp-stone', 'aria-hidden': 'true' }),
            h('div', { class: 'lp-preview-meta' }, titleEl, urlText),
        ),
        h('div', { class: 'lp-preview-controls' },
            h('div', { class: 'lp-preview-presets', role: 'group', 'aria-label': t('lapis.editor.viewport_size') }, ...Object.values(presetButtons)),
            rotateBtn,
            sizeReadout,
        ),
        h('div', { class: 'lp-preview-actions' }, backBtn),
    );

    const loadingBadge = h('div', { class: 'lp-preview-loading', role: 'status' }, t('lapis.editor.loading'));
    const iframe = h('iframe', {
        class: 'lp-preview-iframe',
        name: 'lapis-responsive-preview',
        title: t('lapis.editor.responsive_preview'),
    });

    iframe.addEventListener('load', () => {
        loadingBadge.hidden = true;
        try {
            const win = iframe.contentWindow;
            const doc = iframe.contentDocument;
            if (!win || win.location.origin !== location.origin) return;
            const current = new URL(win.location.href);
            if (!current.searchParams.has('_lapis_preview')) {
                win.location.replace(previewUrl(current.href));
                return;
            }
            urlText.textContent = displayUrl(current);
            titleEl.textContent = current.pathname === location.pathname ? pageTitle : (doc?.title || displayUrl(current));
            doc?.addEventListener('keydown', (e) => {
                if (e.key === 'Escape') {
                    e.preventDefault();
                    e.stopPropagation();
                    close(true);
                }
            });
            doc?.addEventListener('click', (e) => {
                if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
                const link = e.target.closest?.('a[href]');
                if (!link || link.hasAttribute('download')) return;
                const target = (link.getAttribute('target') ?? '').toLowerCase();
                if (target && target !== '_self') return;
                const rawHref = link.getAttribute('href') ?? '';
                if (!rawHref || rawHref.startsWith('#')) return;
                const next = new URL(link.href, current.href);
                if (next.origin !== location.origin) return;
                if (next.pathname.startsWith('/_lapis/') || next.pathname.startsWith('/uploads/') || next.pathname.startsWith('/assets/')) return;
                if (next.pathname === current.pathname && next.search === current.search && next.hash) return;
                e.preventDefault();
                loadingBadge.hidden = false;
                iframe.src = previewUrl(next.href);
            });
        } catch {
            // Cross-origin frame navigation: leave intact.
        }
    });

    const startResize = (e) => {
        if (e.button !== 0) return;
        e.preventDefault();
        frameWrap.classList.add('lp-resizing');
        resizeHandle.setPointerCapture(e.pointerId);
        const startX = e.clientX;
        const startWidth = width;
        const multiplier = frameWrap.offsetWidth + 64 <= stage.clientWidth ? 2 : 1;

        const onMove = (ev) => {
            setDimensions(startWidth + (ev.clientX - startX) * multiplier, height);
        };
        const onUp = () => {
            frameWrap.classList.remove('lp-resizing');
            resizeHandle.removeEventListener('pointermove', onMove);
            resizeHandle.removeEventListener('pointerup', onUp);
            resizeHandle.removeEventListener('pointercancel', onUp);
        };
        resizeHandle.addEventListener('pointermove', onMove);
        resizeHandle.addEventListener('pointerup', onUp);
        resizeHandle.addEventListener('pointercancel', onUp);
    };

    const resizeHandle = h('div', {
        class: 'lp-preview-resize',
        role: 'separator',
        'aria-orientation': 'vertical',
        tabindex: '0',
        'aria-label': t('lapis.editor.resize_viewport'),
        'aria-valuemin': String(MIN_WIDTH),
        'aria-valuemax': String(MAX_WIDTH),
        'aria-valuenow': String(width),
        title: t('lapis.editor.resize_viewport'),
        onpointerdown: startResize,
        onkeydown: (e) => {
            if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
            e.preventDefault();
            const step = e.shiftKey ? 50 : 10;
            setDimensions(width + (e.key === 'ArrowRight' ? step : -step), height);
        },
    });

    const frameWrap = h('div', { class: 'lp-preview-frame', style: `width:${width}px;height:${height}px` }, resizeHandle, iframe, loadingBadge);
    const stage = h('div', { class: 'lp-preview-stage' }, frameWrap);

    overlay = h('div', {
        class: 'lp-preview-overlay',
        role: 'dialog',
        'aria-modal': 'true',
        'aria-label': t('lapis.editor.responsive_preview'),
        tabindex: '-1',
    }, bar, stage);
    overlay.addEventListener('keydown', trapFocus(overlay));

    ui.append(overlay);
    overlay.focus({ preventScroll: true });

    await flushAll();
    if (overlay?.isConnected) {
        iframe.src = previewUrl();
    }
}
