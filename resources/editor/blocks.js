/**
 * Inline blocks: editing, autosave, failed-save recovery, link popover, and revision history.
 */

import { fieldsPanel, pickImage } from './controls.js';
import { canCrop, cropImage, placeRatio } from './crop.js';
import { ApiError, api, cleanPastedHtml, debounce, fetchPages, field, h, htmlToText, icon, isSafeHref, state, t } from './core.js';
import { diffBadge, renderDiff } from './diff.js';
import { showFormatBar } from './format-bar.js';
import { clearNotice, els, lapis, notice, pluginBlockTypes, setStatus, shadow, toast, trapFocus, ui, updatePending, autofocus } from './shell.js';
import { remember } from './undo.js';

export const blocks = new Map(); // element -> { save: debounced fn }
export const saving = new Set();

const UNSAVED_KEY = 'lapis.unsaved';
const UNSAVED_MAX_AGE = 7 * 24 * 3600 * 1000;

export const unsaved = {
    all() { try { return JSON.parse(localStorage.getItem(UNSAVED_KEY)) ?? {}; } catch { return {}; } },
    write(all) { try { localStorage.setItem(UNSAVED_KEY, JSON.stringify(all)); } catch { /* private mode or full */ } },
    put(key, type, value) { this.write({ ...this.all(), [key]: { type, value, at: Date.now() } }); },
    drop(key) { const all = this.all(); delete all[key]; this.write(all); },
};

const backupKey = (el) => `${location.pathname}|${el.dataset.lapisScope}|${el.dataset.lapisBlock}`;

export const recovery = { failed: new Set(), problem: null, timer: null, attempt: 0 };

export function editLink(el, value) {
    return new Promise((resolve) => {
        const rect = el.getBoundingClientRect();
        const label = h('input', { class: 'lp-input', value: value.label });
        const href = h('input', { class: 'lp-input', value: value.href, list: 'lp-page-urls', placeholder: t('lapis.editor.page_https') });
        const newTab = h('input', { type: 'checkbox', checked: Boolean(value.newTab) });
        const datalist = h('datalist', { id: 'lp-page-urls' });
        fetchPages().then((items) => datalist.replaceChildren(...items.filter((p) => !p.endpoint).map((p) => h('option', { value: p.url }, p.title)))).catch(() => {});

        let picking = false;
        const close = (result) => {
            pop.remove();
            document.removeEventListener('mousedown', outside, true);
            resolve(result);
            if (!picking && result === null) el.focus?.({ preventScroll: true });
        };
        const outside = (e) => { if (!picking && !e.composedPath().includes(pop)) close(null); };

        const pickFile = async () => {
            picking = true;
            const picked = await pickImage({ src: href.value, alt: '' }, { withAlt: false, kind: 'document', title: t('lapis.editor.choose_file') });
            picking = false;

            if (picked?.src) {
                href.value = picked.src;
                if (!label.value.trim() && picked.item) label.value = picked.item.name.replace(/\.[^.]+$/, '');
                if (picked.item?.mime === 'application/pdf') newTab.checked = true;
            }
            href.focus();
        };
        setTimeout(() => document.addEventListener('mousedown', outside, true));

        const submit = (e) => {
            e.preventDefault();
            if (href.value.trim() && !isSafeHref(href.value)) {
                toast(t('lapis.common.invalid_value'), 'error');
                href.focus();
                return;
            }
            close({ label: label.value, href: href.value, newTab: newTab.checked });
        };

        const pop = h('form', { class: 'lp-popover', role: 'dialog', 'aria-label': t('lapis.editor.link'), onsubmit: submit, onkeydown: (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(null); } } },
            field(t('lapis.editor.label'), label),
            field(t('lapis.editor.target'), href),
            h('button', { class: 'lp-btn lp-btn-secondary lp-pick-file', type: 'button', onclick: pickFile }, t('lapis.editor.file_from_media_library')),
            datalist,
            h('label', { class: 'lp-check' }, newTab, t('lapis.editor.open_in_new_tab')),
            h('div', { class: 'lp-actions' },
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', style: 'margin-right:auto', onclick: () => { close(null); showHistory(el); } }, t('lapis.editor.earlier_versions')),
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => close(null) }, t('lapis.editor.cancel')),
                h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('lapis.editor.done')),
            ),
        );

        ui.append(pop);
        const popHeight = pop.offsetHeight;
        const drawerHeight = els.bar?.offsetHeight ?? 48;
        const maxTop = Math.max(8, innerHeight - drawerHeight - popHeight - 8);
        const below = rect.bottom + 8;
        const above = rect.top - popHeight - 8;
        const top = below <= maxTop ? below : (above >= 8 ? above : maxTop);
        pop.style.top = top + 'px';
        pop.style.left = Math.max(8, Math.min(rect.left, innerWidth - pop.offsetWidth - 8)) + 'px';
        label.focus();
    });
}

export function blockPayload(el) {
    const type = el.dataset.lapisType;

    if (type === 'richtext') return el.innerHTML;
    if (type === 'text') return el.innerText.replace(/ /g, ' ').replace(/\n{3,}/g, '\n\n').trim();

    return el._lapisValue;
}

/** The same block wherever the page shows it (a header and a footer may share one). */
const sameBlock = (el) => document.querySelectorAll(`[data-lapis-scope="${CSS.escape(el.dataset.lapisScope)}"][data-lapis-block="${CSS.escape(el.dataset.lapisBlock)}"]`);

/** Puts a stored value into the block's element, as the server would render it. */
function setBlockValue(el, type, value) {
    if (type === 'text') el.innerText = value ?? '';
    else if (type === 'richtext') el.innerHTML = value ?? '';
    else if (type === 'image') { el._lapisValue = value; if (value?.src) el.src = value.src; el.alt = value?.alt ?? ''; }
    else if (pluginBlockTypes.has(type) || state.blockTypes?.[type]) el._lapisValue = value;
    else if (type === 'link') { el._lapisValue = value; el.textContent = value?.label ?? ''; el.setAttribute('href', value?.href || '#'); }
}

/**
 * Saves the block's draft. It sends the version the page was loaded with: a
 * block someone else saved since comes back as 409, and the editor chooses
 * whose version stays (force: true saves over theirs). record: false keeps
 * the save out of undo (undo and redo themselves).
 */
export async function saveBlock(el, { force = false, record = true } = {}) {
    const value = blockPayload(el);
    const serialized = JSON.stringify(value);

    if (el._lapisLast === serialized || el._lapisConflict) return;

    const seq = (el._lapisSeq = (el._lapisSeq ?? 0) + 1);
    const key = backupKey(el);
    unsaved.put(key, el.dataset.lapisType, value);

    const promise = (async () => {
        setStatus(t('lapis.editor.saving'));

        try {
            const result = await api('block', {
                scope: el.dataset.lapisScope,
                name: el.dataset.lapisBlock,
                type: el.dataset.lapisType,
                value,
                ...(el.dataset.lapisSize ? { size: el.dataset.lapisSize } : {}),
                ...(force ? { force: true } : el.dataset.lapisVersion !== undefined ? { expected_version: Number(el.dataset.lapisVersion) } : {}),
            });

            if (result.scope !== el.dataset.lapisScope) {
                const old = el.dataset.lapisScope;
                document.querySelectorAll(`[data-lapis-scope="${CSS.escape(old)}"]`).forEach((b) => { b.dataset.lapisScope = result.scope; });
                state.page.scope = result.scope;
                state.page.exists = true;
                if (result.scope.startsWith('page:')) state.page.id = Number(result.scope.slice(5));
            }

            sameBlock(el).forEach((other) => { other.dataset.lapisVersion = result.version; });

            if (seq === el._lapisSeq) {
                // A new block (a duplicate's) has no earlier value to go back to.
                if (record && el._lapisLast) remember(el, el._lapisLast, serialized);
                el._lapisLast = serialized;
                unsaved.drop(key);
                if (typeof result.html === 'string') el.innerHTML = result.html;
                if (result.image) applyVariant(el, result.image);
                recovery.failed.delete(el);

                sameBlock(el).forEach((other) => {
                    other.setAttribute('data-lapis-draft', '');
                    if (other !== el && other.dataset.lapisType === el.dataset.lapisType && ['text', 'richtext'].includes(el.dataset.lapisType)) {
                        other.innerHTML = el.innerHTML;
                    }
                });
            }

            updatePending(result.pending);
            setStatus(t('lapis.editor.draft_saved'));
            if (recovery.failed.size === 0) recovered();
        } catch (error) {
            if (error instanceof ApiError && error.status === 409 && error.data?.conflict) {
                await resolveConflict(el, error.data, key);
            } else if (seq === el._lapisSeq) {
                el._lapisDirty = true;
                saveFailed(el, error);
            }
        }
    })();

    saving.add(promise);
    promise.finally(() => saving.delete(promise));

    return promise;
}

/** Someone else saved the block since this page loaded: the editor picks whose version stays. */
async function resolveConflict(el, data, key) {
    if (el._lapisConflict) return; // a later save of the same edit got the same answer
    el._lapisConflict = true;
    blocks.get(el)?.save.cancel();
    setStatus(t('lapis.editor.not_saved'), true);

    const { showConflict } = await import('./conflict.js');
    const keepMine = await showConflict(data, blockPayload(el));
    el._lapisConflict = false;

    if (keepMine) {
        el._lapisLast = null;
        await saveBlock(el, { force: true });
        return;
    }

    sameBlock(el).forEach((other) => {
        if (other.dataset.lapisType === el.dataset.lapisType) setBlockValue(other, el.dataset.lapisType, data.current_value);
        other.dataset.lapisVersion = data.current_version;
    });
    el._lapisLast = JSON.stringify(blockPayload(el));
    el._lapisDirty = false;
    unsaved.drop(key);
    setStatus('');
}

function saveFailed(el, error) {
    if (!(error instanceof ApiError) || !error.recoverable) {
        setStatus(t('lapis.editor.save_failed'), true);
        toast(error.message, 'error');
        return;
    }

    recovery.failed.add(el);
    recovery.problem = error.kind;
    setStatus(t('lapis.editor.not_saved'), true);

    if (error.kind === 'auth' || error.kind === 'token') {
        notice(t('lapis.editor.session_has_expired_i_kept'), {
            label: t('lapis.editor.sign_in_in_new_tab'),
            run: () => window.open(`${state.prefix}/login?redirect=${encodeURIComponent(location.pathname)}`, '_blank', 'noopener'),
        });
    } else if (error.kind === 'offline') {
        notice(t('lapis.editor.no_connection_i_kept_changes'));
        scheduleRetry();
    } else {
        notice(t('lapis.editor.server_could_not_save_change'), { label: t('lapis.editor.retry_now'), run: retryFailed });
        scheduleRetry();
    }
}

function scheduleRetry() {
    clearTimeout(recovery.timer);
    const delay = [5, 15, 30, 60][Math.min(recovery.attempt++, 3)] * 1000;
    recovery.timer = setTimeout(retryFailed, delay);
}

let retrying = false;

async function retryFailed() {
    if (retrying || recovery.failed.size === 0) return;
    retrying = true;

    try {
        if (recovery.problem === 'auth' || recovery.problem === 'token') {
            try {
                state.token = (await api('session')).token;
            } catch {
                return;
            }
        }

        const pending = [...recovery.failed];
        recovery.failed.clear();
        await Promise.all(pending.map((el) => { el._lapisDirty = false; return saveBlock(el); }));
        if (recovery.failed.size === 0) recovered();
    } finally {
        retrying = false;
    }
}

function recovered() {
    if (recovery.problem === null) return;
    recovery.problem = null;
    recovery.attempt = 0;
    clearTimeout(recovery.timer);
    clearNotice();
    toast(t('lapis.editor.all_changes_saved'));
}

export function initRecoveryListeners() {
    addEventListener('online', retryFailed);
    addEventListener('focus', retryFailed);
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') retryFailed(); });
}

export function restoreUnsaved() {
    for (const [key, entry] of Object.entries(unsaved.all())) {
        if (Date.now() - entry.at > UNSAVED_MAX_AGE) unsaved.drop(key);
    }

    const all = unsaved.all();
    const seen = new Set();
    let restored = 0;

    for (const el of blocks.keys()) {
        const key = backupKey(el);
        if (seen.has(key)) continue;
        const entry = all[key];
        if (!entry || entry.type !== el.dataset.lapisType) continue;
        seen.add(key);
        if (JSON.stringify(entry.value) === JSON.stringify(blockPayload(el))) { unsaved.drop(key); continue; }

        setBlockValue(el, entry.type, entry.value);

        restored++;
        saveBlock(el);
    }

    if (restored) toast(t('lapis.editor.i_restored_count_unsaved_changes', { count: restored }));
}

export function applyVariant(el, image) {
    el.src = image.src;
    if (image.srcset) el.srcset = image.srcset; else el.removeAttribute('srcset');
    if (!el.hasAttribute('data-lapis-fixed-size')) { el.width = image.width; el.height = image.height; }
}

/** Crop & rotate for this place only: saved like any change (undo included), the server answers with the new variant. */
async function editCrop(el) {
    const { src, alt } = el._lapisValue;
    const result = await cropImage(el._lapisValue, placeRatio(el.dataset.lapisSize));
    if (!result) return;
    el._lapisValue = { src, alt, ...(result.rotate ? { rotate: result.rotate } : {}), ...(result.crop ? { crop: result.crop } : {}) };
    saveBlock(el);
}

export async function flushAll() {
    for (const [el, entry] of blocks) if (el._lapisDirty) entry.save.flush();
    await Promise.all([...saving]);
}

export function initBlock(el) {
    // Back on the page (undo of removing its item): its listeners are still there.
    if (el._lapisSave) { blocks.set(el, { save: el._lapisSave }); return; }

    const type = el.dataset.lapisType;
    const save = debounce(() => { el._lapisDirty = false; return saveBlock(el); }, 900);
    el._lapisSave = save;
    blocks.set(el, { save });

    const declared = state.blockTypes?.[type];
    const def = pluginBlockTypes.get(type) ?? (declared?.fields ? {
        title: t('lapis.editor.click_edit_type', { type: declared.label || type }),
        edit: (_el, value) => fieldsPanel({ title: declared.label || type, fields: declared.fields, value }),
    } : null);

    if (def) {
        el._lapisValue = JSON.parse(el.dataset.lapisValue ?? 'null');
        el._lapisLast = JSON.stringify(el._lapisValue);
        el.setAttribute('tabindex', '0');
        el.setAttribute('role', 'button');
        el.setAttribute('title', def.title ?? t('lapis.editor.click_edit'));
        [...el.children].forEach((child) => { child.inert = true; });

        const open = async (e) => {
            e?.preventDefault();
            e?.stopPropagation();
            const value = await def.edit(el, el._lapisValue, lapis);
            if (value === null || value === undefined) return;
            el._lapisValue = value;
            saveBlock(el);
        };

        el.addEventListener('click', open);
        el.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(e); } });
        return;
    }

    if (type === 'text' || type === 'richtext') {
        el._lapisLast = JSON.stringify(blockPayload(el));
        el.setAttribute('contenteditable', type === 'text' ? 'plaintext-only' : 'true');
        if (type === 'text' && el.contentEditable !== 'plaintext-only') el.setAttribute('contenteditable', 'true');
        el.setAttribute('spellcheck', 'true');
        el.setAttribute('role', 'textbox');
        if (type === 'richtext' || el.hasAttribute('data-lapis-multiline')) el.setAttribute('aria-multiline', 'true');
        el.setAttribute('aria-label', el.dataset.lapisBlock);

        el.addEventListener('input', () => { el._lapisDirty = true; setStatus(t('lapis.editor.changed')); save(); });
        el.addEventListener('blur', () => { if (el._lapisDirty) save.flush(); });
        el.addEventListener('focus', () => { if (type === 'richtext') showFormatBar(el); showHistoryChip(el); });

        el.addEventListener('keydown', (e) => {
            if (type === 'text' && e.key === 'Enter' && !el.hasAttribute('data-lapis-multiline')) {
                e.preventDefault();
                el.blur();
            }
            if (e.key === 'Escape') { e.stopPropagation(); el.blur(); }
        });

        el.addEventListener('paste', (e) => {
            e.preventDefault();
            const html = e.clipboardData.getData('text/html');
            const text = e.clipboardData.getData('text/plain');

            if (type === 'richtext' && html) {
                document.execCommand('insertHTML', false, cleanPastedHtml(html));
            } else {
                document.execCommand('insertText', false, text);
            }
        });
    }

    if (type === 'image') {
        // The stored value (the src of an upload, not of its variant, with its crop and rotation) when there is one.
        el._lapisValue = el.dataset.lapisValue ? JSON.parse(el.dataset.lapisValue) : { src: el.getAttribute('src') ?? '', alt: el.getAttribute('alt') ?? '' };
        el._lapisLast = JSON.stringify(el._lapisValue);
        el.setAttribute('tabindex', '0');
        el.setAttribute('role', 'button');
        el.setAttribute('title', t('lapis.editor.click_replace_image'));

        const open = async (e) => {
            e?.preventDefault();
            e?.stopPropagation();
            const current = el._lapisValue;
            const picked = await pickImage(current, { history: () => showHistory(el), crop: canCrop(current?.src) ? () => editCrop(el) : null });
            if (!picked) return;
            // The same image keeps this place's crop and rotation, a new one starts whole.
            const same = picked.src === current?.src;
            el._lapisValue = { src: picked.src, alt: picked.alt, ...(same ? { rotate: current.rotate, crop: current.crop } : {}) };
            if (picked.src) el.src = picked.src;
            else el.removeAttribute('src');
            el.alt = picked.alt;
            el.removeAttribute('srcset');
            saveBlock(el);
        };

        el.addEventListener('click', open);
        el.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); open(e); } });
    }

    if (type === 'link') {
        el._lapisValue = { label: el.textContent.trim(), href: el.getAttribute('href') ?? '', newTab: el.target === '_blank' };
        el._lapisLast = JSON.stringify(el._lapisValue);
        el.setAttribute('title', t('lapis.editor.click_edit_link'));

        el.addEventListener('click', async (e) => {
            e.preventDefault();
            e.stopPropagation();
            el.classList.add('lapis-active');
            const result = await editLink(el, el._lapisValue);
            el.classList.remove('lapis-active');
            if (!result) return;
            applyLink(el, result);
            saveBlock(el);
        });
    }
}

function applyLink(el, value) {
    el._lapisValue = value;
    el.textContent = value?.label ?? '';
    const href = value?.href && isSafeHref(value.href) ? value.href : '#';
    el.setAttribute('href', href || '#');
    if (value?.newTab) {
        el.target = '_blank';
        el.rel = 'noopener noreferrer';
    } else {
        el.removeAttribute('target');
        el.removeAttribute('rel');
    }
}

export function applyValue(el, value) {
    const type = el.dataset.lapisType;

    if (type === 'text') el.innerText = value ?? '';
    else if (type === 'richtext') el.innerHTML = value ?? '';
    else if (type === 'image') { el._lapisValue = value; if (value?.src) el.src = value.src; else el.removeAttribute('src'); el.removeAttribute('srcset'); el.alt = value?.alt ?? ''; }
    else if (type === 'link') applyLink(el, value);
    else el._lapisValue = value;
}

function revisionPreview(type, value) {
    if (type === 'image') return value?.src ? h('img', { src: value.src, alt: value.alt ?? '', class: 'lp-rev-thumb' }) : h('em', {}, t('lapis.editor.no_image_placeholder'));
    if (type === 'link') return h('span', {}, `${value?.label ?? ''} → ${value?.href ?? ''}`);
    if (type === 'richtext') return h('span', {}, htmlToText(value).trim().slice(0, 160) || t('lapis.editor.empty'));
    if (typeof value === 'string') return h('span', {}, value.slice(0, 160) || t('lapis.editor.empty'));
    return h('code', {}, JSON.stringify(value).slice(0, 160));
}

export async function showHistory(el) {
    const prev = shadow.activeElement ?? document.activeElement;
    let items;
    try {
        items = (await api(`revisions?scope=${encodeURIComponent(el.dataset.lapisScope)}&name=${encodeURIComponent(el.dataset.lapisBlock)}&type=${encodeURIComponent(el.dataset.lapisType)}`)).items;
    } catch (error) {
        toast(error.message, 'error');
        return;
    }

    const close = () => {
        backdrop.remove();
        document.removeEventListener('keydown', onKey, true);
        if (prev?.isConnected) prev.focus({ preventScroll: true });
    };
    const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(); } };
    document.addEventListener('keydown', onKey, true);

    const restore = (item) => {
        applyValue(el, item.value);
        el._lapisDirty = true;
        saveBlock(el);
        close();
        toast(t('lapis.editor.restored_as_draft_goes_live'));
    };

    const renderRevision = (item, i) => {
        const isCurrent = i === 0;
        const hasPrev = i < items.length - 1;
        const diffBox = h('div', { class: 'lp-rev-diff' });
        let mode = isCurrent ? 'previous' : 'restore';

        const paintDiff = () => {
            const activeDiff = mode === 'restore' ? item.restore_diff : item.diff;
            const note = isCurrent && !hasPrev
                ? h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_initial_version'))
                : null;
            diffBox.replaceChildren(...[note, renderDiff(activeDiff)].filter(Boolean));
        };

        let modeToggle = null;
        if (!isCurrent && item.restore_diff && hasPrev && item.diff) {
            const restoreBtn = h('button', {
                type: 'button',
                class: 'lp-diff-tab',
                'aria-pressed': 'true',
                onclick: () => {
                    mode = 'restore';
                    restoreBtn.setAttribute('aria-pressed', 'true');
                    prevBtn.setAttribute('aria-pressed', 'false');
                    paintDiff();
                },
            }, t('lapis.editor.diff_if_restored'));
            const prevBtn = h('button', {
                type: 'button',
                class: 'lp-diff-tab',
                'aria-pressed': 'false',
                onclick: () => {
                    mode = 'previous';
                    restoreBtn.setAttribute('aria-pressed', 'false');
                    prevBtn.setAttribute('aria-pressed', 'true');
                    paintDiff();
                },
            }, t('lapis.editor.diff_vs_previous'));
            modeToggle = h('div', { class: 'lp-diff-tabs', role: 'group' }, restoreBtn, prevBtn);
        }

        paintDiff();

        const summaryBadge = isCurrent ? (hasPrev ? diffBadge(item.diff) : null) : diffBadge(item.restore_diff ?? item.diff);
        const autoOpen = items.length <= 5 || i < 2;

        return h('li', { class: 'lp-rev-row' },
            h('details', { class: 'lp-rev-details', open: autoOpen },
                h('summary', { class: 'lp-rev-summary' },
                    h('div', { class: 'lp-rev-meta' },
                        h('strong', {}, new Date(item.created_at.replace(' ', 'T') + 'Z').toLocaleString(state.locale)),
                        h('span', { class: 'lp-type' }, [item.author, isCurrent ? t('lapis.editor.currently_published') : null].filter(Boolean).join(' · ')),
                        summaryBadge,
                    ),
                    h('div', { class: 'lp-rev-value' }, revisionPreview(el.dataset.lapisType, item.value)),
                ),
                h('div', { class: 'lp-rev-body' },
                    modeToggle,
                    diffBox,
                    isCurrent ? null : h('div', { class: 'lp-rev-actions' },
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => restore(item) }, icon('undo'), t('lapis.editor.restore')),
                    ),
                ),
            ),
        );
    };

    const list = items.length
        ? h('ol', { class: 'lp-revisions lp-list' }, ...items.map(renderRevision))
        : h('p', { class: 'lp-empty' }, t('lapis.editor.block_has_no_published_version'));

    const modal = h('div', { class: 'lp-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': t('lapis.editor.history') },
        h('header', { class: 'lp-panel-head' },
            h('h2', {}, t('lapis.editor.history')),
            h('span', { class: 'lp-panel-meta' }, el.dataset.lapisBlock.replace(/\.[a-z0-9_]+\./, ' › ')),
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', onclick: close, title: t('lapis.editor.close'), 'aria-label': t('lapis.editor.close') }, icon('x')),
        ),
        h('div', { class: 'lp-panel-body' }, list),
    );
    modal.addEventListener('keydown', trapFocus(modal));
    const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(); } }, modal);

    ui.append(backdrop);
    autofocus(modal);
}

let historyChip = null;
let historyTarget = null;

export function showHistoryChip(el) {
    historyTarget = el;

    if (!historyChip) {
        historyChip = h('button', {
            class: 'lp-history-chip',
            type: 'button',
            onmousedown: (e) => e.preventDefault(),
            onclick: () => historyTarget && showHistory(historyTarget),
        }, t('lapis.editor.history'));
        ui.append(historyChip);
    }

    historyChip.hidden = false;
    positionHistoryChip();
}

export function positionHistoryChip() {
    if (!historyChip || historyChip.hidden || !historyTarget) return;

    const rect = historyTarget.getBoundingClientRect();
    const limit = innerHeight - 90;
    historyChip.style.visibility = rect.bottom < 0 || rect.top > limit ? 'hidden' : '';
    historyChip.style.top = Math.min(rect.bottom + 6, limit) + 'px';
    historyChip.style.left = Math.max(8, Math.min(rect.right - historyChip.offsetWidth, innerWidth - historyChip.offsetWidth - 8)) + 'px';
}

addEventListener('scroll', positionHistoryChip, { passive: true });
addEventListener('resize', positionHistoryChip);

document.addEventListener('focusout', (e) => {
    if (e.target === historyTarget) setTimeout(() => { if (document.activeElement !== historyTarget && historyChip) historyChip.hidden = true; }, 150);
});
