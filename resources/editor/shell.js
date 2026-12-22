/**
 * Shadow DOM UI shell, toasts, persistent notices, plugin SDK, and async panel router.
 */

import { api, h, icon, isMultilingual, snapshot, state, store, t } from './core.js';

export const host = h('div', { id: 'lapis-editor' });
export const shadow = host.attachShadow({ mode: 'open' });
shadow.append(h('link', { rel: 'stylesheet', href: new URL('./editor.css', import.meta.url).href }));
export const ui = h('div');
shadow.append(ui);
document.body.append(host);
document.body.classList.add('lapis-has-toolbar');

if (state.editMode) document.documentElement.classList.add('lapis-editing');

const toasts = h('div', { class: 'lp-toasts', role: 'status' });
ui.append(toasts);

export const els = {};
let openPanel = null;
let panelLoadSeq = 0;
let previousFocus = null;
let panelTrap = null;

const FOCUSABLE = 'button:not(:disabled), [href], input:not(:disabled):not([type=hidden]), select:not(:disabled), textarea:not(:disabled), [tabindex]:not([tabindex="-1"]), [contenteditable]';

export function trapFocus(container) {
    return (e) => {
        if (e.key !== 'Tab') return;
        const focusables = [...container.querySelectorAll(FOCUSABLE)].filter((el) => el.checkVisibility?.() ?? el.offsetParent !== null);
        if (!focusables.length) return;
        const active = shadow.activeElement ?? document.activeElement;
        const first = focusables[0];
        const last = focusables[focusables.length - 1];
        if (e.shiftKey) {
            if (active === first || !container.contains(active)) { e.preventDefault(); last.focus(); }
        } else if (active === last || !container.contains(active)) {
            e.preventDefault();
            first.focus();
        }
    };
}

/** Called once when the open panel closes (fieldsPanel() resolves through it). */
let onPanelClose = null;
let closeHook = () => {};
let barRenderer = () => {};
let panelLoaders = {};
let fitBarHook = () => {};

export function setBarRenderer(fn) {
    barRenderer = fn;
}

export function setFitBar(fn) {
    fitBarHook = fn;
}

export function setOnClosePanel(fn) {
    closeHook = fn;
}

export function setPanelLoaders(loaders) {
    panelLoaders = loaders;
}

export function getActivePanel() {
    return openPanel;
}

export function setActivePanelState(name, onClose = null) {
    openPanel = name;
    onPanelClose = onClose;
}

export function toast(message, type = 'info', action = null) {
    if (action) {
        let timer;
        const btn = h('button', {
            class: 'lp-notice-action',
            type: 'button',
            onclick: async () => {
                btn.disabled = true;
                clearTimeout(timer);
                try {
                    await action.run();
                } finally {
                    el.remove();
                }
            },
        }, action.label);
        const el = h('div', { class: 'lp-toast lp-notice', role: 'status' }, h('span', {}, message), btn);
        toasts.append(el);
        timer = setTimeout(() => el.remove(), 8000);
        return;
    }

    const el = h('div', { class: 'lp-toast' + (type === 'error' ? ' lp-error' : '') }, message);
    toasts.append(el);
    setTimeout(() => el.remove(), type === 'error' ? 6000 : 3000);
}

/** A message that stays until the problem is gone; at most one at a time. */
let noticeEl = null;

export function notice(message, action = null) {
    noticeEl?.remove();
    noticeEl = h('div', { class: 'lp-toast lp-notice', role: 'alert' },
        h('span', {}, message),
        action ? h('button', { class: 'lp-notice-action', onclick: action.run }, action.label) : null,
    );
    toasts.append(noticeEl);
}

let tipEl = null;

/** A dismissible hint (first-login tips): buttons run their action and close it; `onClose` runs on any close. */
export function tip(message, actions, onClose) {
    tipEl?.remove();
    const close = () => {
        if (!tipEl) return;
        tipEl.remove();
        tipEl = null;
        onClose?.();
    };
    tipEl = h('div', { class: 'lp-tip', role: 'region', 'aria-label': message },
        h('span', {}, message),
        ...actions.map((a) => h('button', { class: 'lp-notice-action', onclick: () => { close(); a.run?.(); } }, a.label)),
    );
    tipEl._lpClose = close;
    ui.append(tipEl);
}

/** Dismisses the onboarding tip once the editor starts using panels. */
export function dismissTip() {
    tipEl?._lpClose?.();
}

export function clearNotice() {
    noticeEl?.remove();
    noticeEl = null;
}

export const pluginPanels = new Map();
export const pluginBlockTypes = new Map();

export const lapis = Object.freeze({
    version: 1,
    get user() { return snapshot(state.user); },
    get locale() { return state.locale; },
    get page() { return snapshot(state.page); },
    can(ability) { return Boolean(state.can?.[ability]); },
    plugin(name) { return snapshot(state.plugins?.[name]); },
    settings: Object.freeze({
        get(key) { return snapshot(state.settings.values?.[key]); },
        async set(keyOrValues, value) {
            const values = typeof keyOrValues === 'string' ? { [keyOrValues]: value } : keyOrValues;
            const result = await api('settings', isMultilingual() ? { values, locale: state.locale } : { values });
            state.settings.values = result.values;
            return snapshot(result.values);
        },
    }),
    h,
    api,
    toast,
    t,
    registerPanel(name, def) {
        if (!/^[a-z][a-z0-9-]*$/.test(name) || ['page', 'pages', 'settings', 'changes', 'media', 'seo', 'submissions', 'data', 'users', 'log', 'account', 'help'].includes(name)) throw new Error(`Invalid panel name: ${name}`);
        pluginPanels.set(name, def);
        if (els.bar) barRenderer();
    },
    registerBlockType(type, def) {
        pluginBlockTypes.set(type, def);
    },
});

export function phpPanel(name) {
    return pluginPanels.has(name) || !state.can?.settings ? null : (state.panels ?? []).find((p) => p.name === name) ?? null;
}

export function pluginPanel(name, def) {
    const body = h('div', { class: 'lp-plugin-panel' });
    const footer = [];

    try {
        def.render?.(body, { close: closePanel, footer: (...nodes) => footer.push(...nodes) });
    } catch (error) {
        body.replaceChildren(h('div', { class: 'lp-callout' }, t('lapis.editor.panel_panel_failed_error', { panel: def.label, error: error.message })));
    }

    return panelShell(def.title ?? def.label, body, footer.length ? footer : null, def.meta ?? null);
}

export async function loadPluginScripts() {
    await Promise.all((state.editorScripts ?? []).map(async (url) => {
        try {
            const module = await import(url);
            await module.default?.(lapis);
        } catch (error) {
            console.error('Lapis plugin', url, error);
            toast(t('lapis.editor.editor_module_plugin_did_not', { plugin: url.split('/')[3] ?? url }), 'error');
        }
    }));
}

export function updatePending(count) {
    state.pending = count;
    const needsApproval = Boolean(state.requireApproval && !state.canPublish);
    els.publish.disabled = count === 0;
    const label = count
        ? (needsApproval ? t('lapis.editor.submit_for_review') : t('lapis.editor.publish'))
        : t('lapis.editor.all_published');
    els.publish.replaceChildren(count ? '' : h('span', { class: 'lp-show-sm', 'aria-hidden': 'true' }, icon('check')), h('span', { class: count ? '' : 'lp-hide-sm' }, label));
    els.publish.setAttribute('aria-label', label);
    els.discard.textContent = t('lapis.editor.count_drafts', { count });
    els.discard.hidden = count === 0;
    els.brandCount.textContent = count;
    els.brandCount.hidden = count === 0;
    if (els.more) fitBarHook();
}

export function setStatus(text, error = false) {
    const changed = els.status.textContent !== text;
    els.status.textContent = text;
    els.status.classList.toggle('lp-error', error);
    if (changed) fitBarHook();
}

export function closePanel({ restoreFocus = true } = {}) {
    panelLoadSeq++;
    const closed = onPanelClose;
    onPanelClose = null;
    closeHook();
    if (panelTrap && els.panel) els.panel.removeEventListener('keydown', panelTrap);
    panelTrap = null;
    els.panel?.remove();
    els.panel = null;
    openPanel = null;
    syncScrim();
    els.bar?.classList.remove('lp-open');
    els.bar?.querySelectorAll('[data-panel]').forEach((b) => b.setAttribute('aria-pressed', 'false'));
    els.more?.setAttribute('aria-pressed', 'false');
    closed?.();
    if (restoreFocus && previousFocus?.isConnected) {
        previousFocus.focus({ preventScroll: true });
    }
    if (restoreFocus) previousFocus = null;
}

export async function togglePanel(name, options = {}) {
    dismissTip();
    if (openPanel === name && !options.create) {
        closePanel();
        return;
    }

    if (openPanel === null) previousFocus = shadow.activeElement ?? document.activeElement;
    closePanel({ restoreFocus: false });
    openPanel = name;
    const seq = ++panelLoadSeq;
    const tool = els.bar.querySelector(`[data-panel="${name}"]`);
    tool?.setAttribute('aria-pressed', 'true');
    if (tool?.hidden) els.more.setAttribute('aria-pressed', 'true');

    let panel;
    const declared = phpPanel(name);

    try {
        if (pluginPanels.has(name)) {
            panel = pluginPanel(name, pluginPanels.get(name));
        } else if (declared) {
            const render = await panelLoaders.settings();
            panel = render({ keys: declared.settings, title: declared.title });
        } else {
            const loader = panelLoaders[name];
            if (!loader) return;
            const render = await loader();
            panel = render(options);
        }
    } catch (error) {
        if (seq === panelLoadSeq) {
            closePanel();
            toast(error.message, 'error');
        }
        return;
    }

    if (seq !== panelLoadSeq || openPanel !== name) return;

    els.panel = panel;
    els.bar.classList.add('lp-open');
    ui.append(panel);
    syncScrim();
    autofocus(panel);
}

const coarsePointer = matchMedia('(pointer: coarse)');
const TEXT_FIELD = 'input:not([type=checkbox], [type=radio], [type=hidden], [type=file], [type=color], :disabled), textarea:not(:disabled), [contenteditable]';

export function autofocus(container, fallback = container) {
    const target = coarsePointer.matches ? null : [...container.querySelectorAll(TEXT_FIELD)].find((el) => el.checkVisibility()) ?? null;
    const hostEl = target ?? fallback.closest?.('.lp-panel') ?? fallback;
    if (!target && !hostEl.hasAttribute('tabindex')) hostEl.setAttribute('tabindex', '-1');
    (target ?? hostEl).focus({ preventScroll: true });
}

export function panelShell(title, body, foot = null, meta = null) {
    const wide = store.get().wide === true;
    const resizeLabel = wide ? t('lapis.editor.smaller') : t('lapis.editor.larger');
    const resize = h('button', {
        class: 'lp-btn lp-icon-btn lp-panel-resize',
        type: 'button',
        title: resizeLabel,
        'aria-label': resizeLabel,
        'aria-pressed': String(wide),
        onclick: () => setWide(!panel.classList.contains('lp-panel-wide')),
    }, icon(wide ? 'shrink' : 'expand'));

    const panel = h('section', { class: 'lp-panel' + (wide ? ' lp-panel-wide' : ''), role: 'dialog', 'aria-label': title, 'aria-modal': wide ? 'true' : null },
        h('header', { class: 'lp-panel-head' },
            h('h2', {}, title),
            meta ? h('span', { class: 'lp-panel-meta' }, meta) : null,
            resize,
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.close_esc'), 'aria-label': t('lapis.editor.close'), onclick: () => closePanel() }, icon('x')),
        ),
        h('div', { class: 'lp-panel-body' }, body),
        foot ? h('footer', { class: 'lp-panel-foot' }, foot) : null,
    );

    return panel;
}

export function setWide(wide) {
    store.set({ wide });
    const panel = els.panel;
    if (!panel) return;

    panel.classList.toggle('lp-panel-wide', wide);
    if (wide) panel.setAttribute('aria-modal', 'true');
    else panel.removeAttribute('aria-modal');
    const label = wide ? t('lapis.editor.smaller') : t('lapis.editor.larger');
    const button = panel.querySelector('.lp-panel-resize');
    button.setAttribute('aria-pressed', String(wide));
    button.setAttribute('aria-label', label);
    button.title = label;
    button.replaceChildren(icon(wide ? 'shrink' : 'expand'));
    syncScrim();
}

export function syncScrim() {
    const wide = els.panel?.classList.contains('lp-panel-wide');
    if (wide && !els.scrim) {
        els.scrim = h('div', { class: 'lp-scrim', onclick: () => closePanel() });
        ui.prepend(els.scrim);
    } else if (!wide) {
        els.scrim?.remove();
        els.scrim = null;
    }

    if (panelTrap && els.panel) {
        els.panel.removeEventListener('keydown', panelTrap);
        panelTrap = null;
    }
    if (wide && els.panel) {
        panelTrap = trapFocus(els.panel);
        els.panel.addEventListener('keydown', panelTrap);
    }
}
