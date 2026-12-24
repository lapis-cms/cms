/**
 * Lapis inline editor entry point.
 *
 * Loaded only for signed-in editors. Renders the floating toolbar inside the
 * shadow shell, wires lazy-loaded panels, and initializes blocks, repeats and sections.
 */

import { blocks, flushAll, initBlock, initRecoveryListeners, recovery, restoreUnsaved, saving, unsaved } from './blocks.js';
import { api, debounce, h, icon, isMultilingual, localePrefix, state, store, t } from './core.js';
import './help.js';
import { hidePanelFormatBar } from './format-bar.js';
import { initPresence, presenceBadge } from './presence.js';
import { isPreviewOpen, openResponsivePreview } from './preview.js';
import { initRepeat } from './repeat.js';
import { initSections } from './sections.js';
import { closePanel, els, getActivePanel, loadPluginScripts, pluginPanels, setBarRenderer, setFitBar, setOnClosePanel, setPanelLoaders, setStatus, toast, togglePanel, ui, updatePending } from './shell.js';
import { openCreateTranslationModal } from './translate-modal.js';
import { forget, redo, syncUndo, undo } from './undo.js';

const unreadSubmissions = () => (state.forms ?? []).reduce((sum, f) => sum + f.unread, 0);

function secondary(name, label, title, count = 0) {
    return h('button', { class: 'lp-btn', 'data-panel': name, 'data-label': label, 'data-secondary': '', hidden: true, onclick: () => togglePanel(name), title },
        label,
        count ? h('span', { class: 'lp-count lp-count-inline' }, String(count)) : null,
    );
}

const PRIMARY = ['preview', 'media', 'pages', 'page'];

function fitBar() {
    const bar = els.bar;
    if (!bar || bar.classList.contains('lp-collapsed')) return;

    const primary = PRIMARY
        .map((name) => bar.querySelector(`:scope > [data-tool="${name}"], :scope > [data-panel="${name}"]:not([data-secondary])`))
        .filter(Boolean);
    primary.forEach((tool) => { tool.hidden = false; });

    const overflowing = () => bar.scrollWidth > bar.clientWidth + 1;
    for (const tool of primary) {
        if (!overflowing()) break;
        tool.hidden = true;
    }
}

function toggleLangMenu(force) {
    if (!els.lang) return;
    const open = force ?? !els.langMenu;
    els.langMenu?.remove();
    els.langMenu = null;
    els.lang.setAttribute('aria-expanded', String(open));
    if (!open) return;
    toggleMoreMenu(false);

    const translations = state.translations ?? {};
    const entries = Object.entries(state.locales ?? {});

    const item = ([code, name]) => {
        const alt = translations[code];
        const isCurrent = code === state.locale;
        const exists = Boolean(alt?.exists);
        const status = !exists ? 'missing' : (alt.status === 'published' ? 'published' : 'draft');
        const statusText = status === 'published'
            ? t('lapis.editor.public')
            : status === 'draft'
                ? t('lapis.editor.hidden')
                : t('lapis.editor.translation_missing');

        const linking = Boolean(state.linkTranslations);
        const stale = linking && Boolean(alt?.stale);
        const label = linking
            ? `${name} (${code.toUpperCase()}) — ${stale ? t('lapis.editor.outdated_hint') : statusText}`
            : `${name} (${code.toUpperCase()})`;

        return h('button', {
            class: 'lp-btn lp-lang-item',
            role: 'menuitemradio',
            type: 'button',
            'aria-checked': String(isCurrent),
            'aria-label': label,
            title: stale ? t('lapis.editor.outdated_hint') : null,
            onclick: async () => {
                toggleLangMenu(false);
                if (isCurrent) return;
                if (!linking || (exists && alt?.url)) {
                    await flushAll();
                    location.href = alt?.url ?? localePrefix(code);
                    return;
                }
                if (state.notFound) {
                    await flushAll();
                    location.href = alt?.url ?? localePrefix(code);
                    return;
                }
                openCreateTranslationModal({ targetLocale: code, sourcePage: state.page });
            },
        },
            linking ? h('span', { class: `lp-lang-dot lp-lang-dot-${status}${stale ? ' lp-lang-dot-stale' : ''}`, 'aria-hidden': 'true' }) : null,
            h('span', { class: 'lp-lang-item-name' }, name),
            h('span', { class: 'lp-lang-item-code' }, code.toUpperCase()),
            h('span', { class: 'lp-lang-item-mark', 'aria-hidden': 'true' },
                isCurrent ? icon('check') : (linking && !exists && !state.notFound ? icon('plus') : null),
            ),
        );
    };

    const rect = els.lang.getBoundingClientRect();
    els.langMenu = h('div', {
        class: 'lp-more-menu lp-lang-menu',
        role: 'menu',
        'aria-label': t('lapis.editor.languages'),
        onkeydown: (e) => {
            const items = [...els.langMenu.querySelectorAll('[role="menuitemradio"]')];
            const index = items.indexOf(e.target);
            if (!items.length) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(index + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(index - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
            else if (e.key === 'Tab') { toggleLangMenu(false); }
        },
    }, ...entries.map(item));

    els.langMenu.style.left = Math.min(Math.max(rect.left, 8), Math.max(8, innerWidth - 236)) + 'px';
    els.langMenu.style.bottom = (innerHeight - rect.top + 8) + 'px';
    ui.append(els.langMenu);
    (els.langMenu.querySelector('[aria-checked="true"]') ?? els.langMenu.querySelector('button'))?.focus();
}

function toggleMoreMenu(force) {
    const open = force ?? !els.moreMenu;
    els.moreMenu?.remove();
    els.moreMenu = null;
    els.more?.setAttribute('aria-expanded', String(open));
    if (!open) return;
    toggleLangMenu(false);

    const hidden = [...els.bar.querySelectorAll(':scope > :is([data-panel], [data-tool])[hidden]')];
    const primary = hidden.filter((tool) => !tool.hasAttribute('data-secondary'));
    const secondaryTools = hidden.filter((tool) => tool.hasAttribute('data-secondary'));
    const item = (tool) => h('button', {
        class: 'lp-btn',
        role: 'menuitem',
        type: 'button',
        'aria-current': tool.getAttribute('aria-pressed') === 'true' ? 'true' : null,
        onclick: () => { toggleMoreMenu(false); tool.click(); },
    }, tool.dataset.label ?? (tool.textContent.trim() || tool.title), ...[...tool.querySelectorAll('.lp-count')].map((c) => c.cloneNode(true)));

    const draftsHidden = els.discard && !els.discard.hidden && getComputedStyle(els.discard).display === 'none';
    const draftsItem = draftsHidden ? h('button', {
        class: 'lp-btn',
        role: 'menuitem',
        type: 'button',
        'aria-current': getActivePanel() === 'changes' ? 'true' : null,
        onclick: () => { toggleMoreMenu(false); togglePanel('changes'); },
    }, els.discard.textContent.trim()) : null;

    const rect = els.more.getBoundingClientRect();
    els.moreMenu = h('div', {
        class: 'lp-more-menu',
        role: 'menu',
        onkeydown: (e) => {
            const items = [...els.moreMenu.querySelectorAll('[role="menuitem"]')];
            const index = items.indexOf(e.target);
            if (!items.length) return;
            if (e.key === 'ArrowDown') { e.preventDefault(); items[(index + 1) % items.length].focus(); }
            else if (e.key === 'ArrowUp') { e.preventDefault(); items[(index - 1 + items.length) % items.length].focus(); }
            else if (e.key === 'Home') { e.preventDefault(); items[0].focus(); }
            else if (e.key === 'End') { e.preventDefault(); items[items.length - 1].focus(); }
        },
    },
        draftsItem,
        draftsItem && (primary.length || secondaryTools.length) ? h('hr', { class: 'lp-menu-sep' }) : null,
        ...primary.map(item),
        primary.length && secondaryTools.length ? h('hr', { class: 'lp-menu-sep' }) : null,
        ...secondaryTools.map(item),
        h('hr', { class: 'lp-menu-sep' }),
        h('button', { class: 'lp-btn', role: 'menuitem', type: 'button', 'aria-current': getActivePanel() === 'account' ? 'true' : null, onclick: () => { toggleMoreMenu(false); togglePanel('account'); } }, icon('cog'), t('lapis.editor.account')),
        h('button', { class: 'lp-btn', role: 'menuitem', type: 'button', title: state.user?.email ?? '', onclick: () => { toggleMoreMenu(false); logout(); } },
            icon('logout'), t('lapis.editor.sign_out'), state.user?.email ? h('small', { class: 'lp-menu-meta' }, state.user.email) : null),
        h('button', { class: 'lp-btn', role: 'menuitem', type: 'button', onclick: () => { toggleMoreMenu(false); signOutOthers(); } }, icon('logout'), t('lapis.editor.sign_out_other_devices')),
        h('button', { class: 'lp-btn', role: 'menuitem', type: 'button', onclick: () => { toggleMoreMenu(false); toggleCollapsed(true); } }, icon('down'), t('lapis.editor.collapse_toolbar')),
    );
    els.moreMenu.style.right = Math.max(innerWidth - rect.right, 8) + 'px';
    els.moreMenu.style.bottom = (innerHeight - rect.top + 8) + 'px';
    ui.append(els.moreMenu);
    els.moreMenu.querySelector('button')?.focus();
}

function toggleCollapsed(force) {
    const collapsed = force ?? !els.bar.classList.contains('lp-collapsed');
    store.set({ collapsed });
    if (collapsed) {
        toggleLangMenu(false);
        toggleMoreMenu(false);
        toggleReviewPopover(false);
        closePanel();
    }
    renderBar();
}

async function toggleEditMode() {
    await flushAll();
    try {
        await api('mode', { edit: !state.editMode });
        location.reload();
    } catch (error) {
        toast(error.message, 'error');
    }
}

let leaving = false;
let publishing = false;
let submittingReview = false;

function toggleReviewPopover(force) {
    const open = force ?? !els.reviewPopover;
    els.reviewPopover?.remove();
    els.reviewPopover = null;
    if (!open || !els.publish) return;
    toggleLangMenu(false);
    toggleMoreMenu(false);

    const noteInput = h('textarea', {
        class: 'lp-textarea',
        rows: 2,
        placeholder: t('lapis.editor.submit_for_review_note_placeholder'),
        'aria-label': t('lapis.editor.submit_for_review_note_placeholder'),
    });
    const sendBtn = h('button', {
        class: 'lp-btn lp-btn-primary lp-btn-sm',
        type: 'button',
        onclick: async () => {
            sendBtn.disabled = true;
            const ok = await submitForReview(state.page.scope, state.page.id ?? null, noteInput.value);
            sendBtn.disabled = false;
            if (ok) toggleReviewPopover(false);
        },
    }, t('lapis.editor.submit_for_review'));

    els.reviewPopover = h('div', {
        class: 'lp-popover lp-review-popover',
        role: 'dialog',
        'aria-label': t('lapis.editor.submit_for_review'),
    },
        h('strong', {}, t('lapis.editor.submit_for_review')),
        h('p', { class: 'lp-help' }, t('lapis.editor.submit_for_review_hint')),
        noteInput,
        h('div', { class: 'lp-actions' },
            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => toggleReviewPopover(false) }, t('lapis.editor.cancel')),
            sendBtn,
        ),
    );
    const rect = els.publish.getBoundingClientRect();
    els.reviewPopover.style.right = Math.max(innerWidth - rect.right, 8) + 'px';
    els.reviewPopover.style.bottom = (innerHeight - rect.top + 8) + 'px';
    ui.append(els.reviewPopover);
    noteInput.focus();
}

async function submitForReview(scope, pageId = null, note = '') {
    if (submittingReview) return false;
    submittingReview = true;
    try {
        await flushAll();
        const result = await api('reviews/submit', { scope, page_id: pageId, note });
        state.pendingReviews = result.pendingReviews ?? ((state.pendingReviews ?? 0) + 1);
        if (scope === state.page.scope) state.currentScopePendingReview = true;
        updateReviewBadge();
        toast(t('lapis.editor.review_submitted'));
        setStatus('');
        if (getActivePanel() === 'changes') togglePanel('changes', { create: true });
        return true;
    } catch (error) {
        toast(error.message, 'error');
        return false;
    } finally {
        submittingReview = false;
    }
}

function updateReviewBadge() {
    if (!els.reviewBadge) return;
    const count = state.pendingReviews ?? 0;
    const show = Boolean(state.requireApproval && (state.currentScopePendingReview || (state.canPublish && count > 0)));
    els.reviewBadge.hidden = !show;
    els.reviewBadge.textContent = state.canPublish && count > 0
        ? `${t('lapis.editor.pending_review')} (${count})`
        : t('lapis.editor.pending_review');
}

async function publish(scopes = null) {
    if (publishing) return;
    publishing = true;
    if (els.publish) els.publish.disabled = true;

    try {
        await flushAll();
        const result = await api('publish', scopes ? { scopes } : {});
        updatePending(result.pending);
        forget(scopes);
        const done = (el) => !scopes || scopes.includes(el.dataset.lapisScope);
        document.querySelectorAll('[data-lapis-draft]').forEach((el) => { if (done(el)) el.removeAttribute('data-lapis-draft'); });
        toast(t('lapis.editor.count_drafts_published', { count: result.published }));
        setStatus('');
        if (getActivePanel() === 'changes') scopes && result.pending ? togglePanel('changes', { create: true }) : closePanel();
    } catch (error) {
        toast(error.message, 'error');
    } finally {
        publishing = false;
        updatePending(state.pending);
    }
}

async function discard(scopes = null) {
    if (!confirm(scopes ? t('lapis.editor.discard_unpublished_changes_page_cannot') : t('lapis.editor.discard_all_unpublished_changes_cannot'))) return;

    const affected = (el) => !scopes || scopes.includes(el.dataset.lapisScope);
    for (const [el, entry] of blocks) {
        if (affected(el)) { entry.save.cancel?.(); el._lapisDirty = false; recovery.failed.delete(el); }
    }
    await Promise.all([...saving]);

    try {
        await api('discard', scopes ? { scopes } : {});
        for (const [key] of Object.entries(unsaved.all())) {
            const scope = key.split('|')[1];
            if (!scopes || scopes.includes(scope)) unsaved.drop(key);
        }
        leaving = true;
        location.reload();
    } catch (error) {
        toast(error.message, 'error');
    }
}

async function signOutOthers() {
    try {
        state.token = (await api('session/sign-out-everywhere', {})).token;
        toast(t('lapis.editor.signed_out_other_devices'));
    } catch (e) { toast(e.message, 'error'); }
}

async function logout() {
    await flushAll();
    const form = h('form', { method: 'post', action: state.prefix + '/logout' }, h('input', { type: 'hidden', name: 'redirect', value: location.pathname }));
    document.body.append(form);
    form.submit();
}

function renderBar() {
    const page = state.page;
    const collapsed = store.get().collapsed === true;

    const needsApproval = Boolean(state.requireApproval && !state.canPublish);
    els.status = h('span', { class: 'lp-status', 'aria-live': 'polite' });
    els.publish = h('button', {
        class: 'lp-btn lp-btn-primary',
        onclick: () => (needsApproval ? toggleReviewPopover() : publish()),
        title: needsApproval ? t('lapis.editor.submit_for_review_hint') : t('lapis.editor.publish_every_draft_ctrl_shift'),
    }, needsApproval ? t('lapis.editor.submit_for_review') : t('lapis.editor.publish'));
    els.reviewBadge = state.requireApproval ? h('button', {
        class: 'lp-badge lp-badge-review',
        type: 'button',
        hidden: true,
        onclick: () => togglePanel('changes'),
    }, t('lapis.editor.pending_review')) : null;
    els.discard = h('button', { class: 'lp-btn lp-drafts lp-hide-sm', onclick: () => togglePanel('changes'), title: t('lapis.editor.unpublished_changes') });
    els.brandCount = h('span', { class: 'lp-count', hidden: true });
    els.lang = isMultilingual() ? h('button', {
        class: 'lp-btn lp-lang-btn',
        type: 'button',
        'aria-haspopup': 'menu',
        'aria-expanded': 'false',
        title: t('lapis.editor.language_current', { language: state.locales?.[state.locale] ?? state.locale.toUpperCase(), code: state.locale.toUpperCase() }),
        'aria-label': t('lapis.editor.language_current', { language: state.locales?.[state.locale] ?? state.locale.toUpperCase(), code: state.locale.toUpperCase() }),
        onclick: () => toggleLangMenu(),
    }, state.locale.toUpperCase(), icon('down')) : null;
    const history = (name, label, title, keys, run) => h('button', { class: `lp-btn lp-icon-btn lp-${name}`, type: 'button', disabled: true, 'aria-label': label, 'aria-keyshortcuts': keys, title, onclick: run }, icon(name));
    els.undo = state.editMode ? history('undo', t('lapis.editor.undo'), t('lapis.editor.undo_ctrl_z'), 'Control+Z Meta+Z', undo) : null;
    els.redo = state.editMode ? history('redo', t('lapis.editor.redo'), t('lapis.editor.redo_ctrl_shift_z'), 'Control+Shift+Z Meta+Shift+Z Control+Y', redo) : null;
    els.redo?.classList.add('lp-hide-sm');

    const bar = h('div', { class: 'lp-bar' + (collapsed ? ' lp-collapsed' : ''), role: 'toolbar', 'aria-label': t('lapis.editor.lapis_editor') },
        h('button', {
            class: 'lp-brand',
            title: collapsed ? t('lapis.editor.expand_toolbar') : t('lapis.editor.collapse_toolbar'),
            'aria-expanded': String(!collapsed),
            onclick: () => toggleCollapsed(),
        }, h('span', { class: 'lp-stone', 'aria-hidden': 'true' }), h('span', { class: 'lp-brand-name' }, 'Lapis'), els.brandCount),
        h('span', { class: 'lp-sep' }),
        h('button', {
            class: 'lp-btn lp-toggle',
            'aria-pressed': String(state.editMode),
            'aria-label': t('lapis.editor.edit'),
            title: t('lapis.editor.editing_on_off_ctrl_e'),
            onclick: toggleEditMode,
        }, h('span', { class: 'lp-switch' }), h('span', { class: 'lp-hide-sm' }, t('lapis.editor.edit'))),
        h('span', { class: 'lp-sep' }),
        h('div', { class: 'lp-page' },
            h('strong', {}, state.notFound ? t('lapis.editor.page_not_exist') : (page.title || t('lapis.editor.untitled_page'))),
            h('span', {}, page.url),
        ),
        state.notFound ? null : h('span', { class: 'lp-badge ' + (page.status === 'published' ? 'lp-badge-published' : 'lp-badge-draft') }, page.status === 'published' ? t('lapis.editor.public') : t('lapis.editor.hidden')),
        els.reviewBadge,
        state.editMode ? presenceBadge() : null,
        els.lang,
        h('span', { class: 'lp-sep lp-hide-sm' }),
        state.notFound
            ? h('button', { class: 'lp-btn', onclick: () => togglePanel('pages', { create: page.path }) }, icon('plus'), t('lapis.editor.create_page'))
            : h('button', { class: 'lp-btn', 'data-panel': 'page', onclick: () => togglePanel('page'), title: t('lapis.editor.page_properties'), 'aria-label': t('lapis.editor.page') }, icon('page'), h('span', { class: 'lp-hide-sm' }, t('lapis.editor.page'))),
        h('button', { class: 'lp-btn', 'data-panel': 'pages', onclick: () => togglePanel('pages'), title: t('lapis.editor.pages'), 'aria-label': t('lapis.editor.pages') }, icon('pages'), h('span', { class: 'lp-hide-sm' }, t('lapis.editor.pages'))),
        h('button', { class: 'lp-btn', 'data-panel': 'media', onclick: () => togglePanel('media'), title: t('lapis.editor.media_library'), 'aria-label': t('lapis.editor.media_library') }, icon('image'), h('span', { class: 'lp-hide-sm' }, t('lapis.editor.media_library'))),
        h('button', { class: 'lp-btn', type: 'button', 'data-tool': 'preview', 'data-label': t('lapis.editor.preview'), onclick: () => openResponsivePreview({ onBeforeOpen: () => { toggleLangMenu(false); toggleMoreMenu(false); } }), title: t('lapis.editor.responsive_preview'), 'aria-label': t('lapis.editor.preview') }, icon('devices'), h('span', { class: 'lp-hide-sm' }, t('lapis.editor.preview'))),
        ...[...pluginPanels].map(([name, def]) => secondary(name, def.label, def.title ?? def.label)),
        ...(state.can?.settings ? state.panels ?? [] : []).filter((p) => !pluginPanels.has(p.name)).map((p) => secondary(p.name, p.label, p.title)),
        state.dataTables?.length ? secondary('data', t('lapis.editor.data'), t('lapis.editor.sites_own_data_tables')) : null,
        (state.forms?.length || state.can?.settings) ? secondary('submissions', t('lapis.editor.submissions'), t('lapis.editor.messages_sent_through_forms'), unreadSubmissions()) : null,
        secondary('help', t('lapis.editor.help'), t('lapis.editor.help_title')),
        secondary('seo', 'SEO', t('lapis.editor.search_engine_optimization_checks_redirects')),
        state.can?.settings ? secondary('settings', t('lapis.editor.settings'), t('lapis.editor.global_settings')) : null,
        state.can?.users ? secondary('users', t('lapis.editor.users'), t('lapis.editor.users_roles')) : null,
        state.can?.log ? secondary('log', t('lapis.editor.log'), t('lapis.editor.who_published_changed_what')) : null,
        h('span', { class: 'lp-sep' }),
        els.undo,
        els.redo,
        els.status,
        els.discard,
        els.publish,
    );

    const unread = unreadSubmissions();
    els.more = h('button', { class: 'lp-btn lp-icon-btn lp-more', 'aria-haspopup': 'menu', 'aria-expanded': 'false', title: t('lapis.editor.more_tools'), 'aria-label': t('lapis.editor.more_tools'), onclick: () => toggleMoreMenu() },
        icon('dots'),
        unread ? h('span', { class: 'lp-count lp-count-dot' }, String(unread)) : null,
    );
    bar.append(els.more);

    els.bar?.remove();
    els.bar = bar;
    ui.prepend(bar);
    updatePending(state.pending);
    updateReviewBadge();
    syncUndo();
    fitBar();
    const active = getActivePanel();
    if (active) {
        const tool = bar.querySelector(`[data-panel="${CSS.escape(active)}"]`);
        tool?.setAttribute('aria-pressed', 'true');
        if (!tool || tool.hidden) els.more.setAttribute('aria-pressed', 'true');
        if (els.panel) bar.classList.add('lp-open');
    }
}

setBarRenderer(renderBar);
setFitBar(fitBar);
setOnClosePanel(hidePanelFormatBar);
setPanelLoaders({
    page: () => import('./panels/page.js').then((m) => m.pagePanel),
    pages: () => import('./panels/pages.js').then((m) => m.pagesPanel),
    settings: () => import('./panels/settings.js').then((m) => m.settingsPanel),
    changes: () => import('./panels/changes.js').then((m) => (opts) => m.changesPanel({ ...opts, onDiscard: discard, onPublish: publish, onSubmitReview: submitForReview, onReviewsChanged: updateReviewBadge })),
    media: () => import('./panels/media.js').then((m) => m.mediaPanel),
    seo: () => import('./panels/seo.js').then((m) => m.seoPanel),
    submissions: () => import('./panels/submissions.js').then((m) => { m.setSubmissionsBarUpdater(renderBar); return m.submissionsPanel; }),
    data: () => import('./panels/data.js').then((m) => m.dataPanel),
    users: () => import('./panels/users.js').then((m) => m.usersPanel),
    account: () => import('./panels/account.js').then((m) => m.accountPanel),
    log: () => import('./panels/log.js').then((m) => m.logPanel),
    help: () => import('./panels/help.js').then((m) => m.helpPanel),
});

addEventListener('resize', debounce(() => { toggleLangMenu(false); toggleMoreMenu(false); toggleReviewPopover(false); fitBar(); }, 150));
document.addEventListener('pointerdown', (e) => {
    const path = e.composedPath();
    if (els.moreMenu && !path.includes(els.moreMenu) && !path.includes(els.more)) toggleMoreMenu(false);
    if (els.langMenu && !path.includes(els.langMenu) && !path.includes(els.lang)) toggleLangMenu(false);
    if (els.reviewPopover && !path.includes(els.reviewPopover) && !path.includes(els.publish)) toggleReviewPopover(false);
});

renderBar();

try {
    const pendingUndo = sessionStorage.getItem('lapis.undoTrash');
    if (pendingUndo) {
        sessionStorage.removeItem('lapis.undoTrash');
        const trashed = JSON.parse(pendingUndo);
        if (trashed?.id) {
            toast(t('lapis.editor.moved_to_trash', { title: trashed.title || t('lapis.editor.untitled') }), 'info', {
                label: t('lapis.editor.undo'),
                run: async () => {
                    try {
                        const restored = await api('pages/restore', { id: trashed.id });
                        location.href = restored.page?.url ?? trashed.url ?? location.href;
                    } catch (error) {
                        toast(error.message, 'error');
                    }
                },
            });
        }
    }
} catch { /* private mode */ }

const CORE_TYPES = ['text', 'richtext', 'image', 'link'];

if (state.editMode) {
    const live = (el) => !el.closest('template');
    document.querySelectorAll('[data-lapis-block]').forEach((el) => { if (live(el) && CORE_TYPES.includes(el.dataset.lapisType)) initBlock(el); });
    document.querySelectorAll('[data-lapis-repeat]').forEach(initRepeat);
    document.querySelectorAll('[data-lapis-sections]').forEach(initSections);
    initPresence(fitBar);

    document.addEventListener('click', (e) => {
        const block = e.target.closest?.('[data-lapis-block]');
        if (block && ['text', 'richtext'].includes(block.dataset.lapisType) && block.closest('a, button, summary, label')) {
            e.preventDefault();
        }
    }, true);
}

initRecoveryListeners();

loadPluginScripts().then(() => {
    if (state.editMode) {
        document.querySelectorAll('[data-lapis-block]').forEach((el) => { if (!el.closest('template') && !CORE_TYPES.includes(el.dataset.lapisType)) initBlock(el); });
        restoreUnsaved();
    }

    document.documentElement.dataset.lapisReady = '';
});

document.addEventListener('keydown', (e) => {
    if (isPreviewOpen()) return;
    const mod = e.ctrlKey || e.metaKey;

    if (mod && e.shiftKey && e.key.toLowerCase() === 's') {
        e.preventDefault();
        // Text typed just now is not a draft yet, so it is not counted in pending.
        flushAll().then(() => { if (state.pending > 0) (state.requireApproval && !state.canPublish ? toggleReviewPopover(true) : publish()); });
        return;
    }
    if (mod && e.key.toLowerCase() === 's') {
        e.preventDefault();
        if (els.panel && e.composedPath().includes(els.panel)) return;
        flushAll().then(() => setStatus(t('lapis.editor.draft_saved')));
        return;
    }
    if (mod && e.key.toLowerCase() === 'e') { e.preventDefault(); toggleEditMode(); return; }
    if (e.key === 'Escape') {
        if (els.reviewPopover) { toggleReviewPopover(false); els.publish?.focus(); return; }
        if (els.langMenu) { toggleLangMenu(false); els.lang?.focus(); return; }
        if (els.moreMenu) { toggleMoreMenu(false); els.more?.focus(); return; }
        if (getActivePanel()) closePanel();
    }
});

addEventListener('beforeunload', (e) => {
    if (leaving) return;

    let dirty = saving.size > 0 || recovery.failed.size > 0;
    for (const el of blocks.keys()) if (el._lapisDirty) dirty = true;

    if (dirty) {
        flushAll();
        e.preventDefault();
    }
});
