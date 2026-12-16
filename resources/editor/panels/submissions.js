/**
 * Form submissions inbox panel (read/unread, CSV export, delete) and admin-only GDPR lookup.
 */

import { api, h, state, t } from '../core.js';
import { els, panelShell, shadow, toast, trapFocus, ui } from '../shell.js';

let barFn = null;
export function setSubmissionsBarUpdater(fn) {
    barFn = fn;
}

const GDPR_TAB = '__gdpr__';

/** Explicit confirmation modal before permanently erasing a person's submissions. */
function confirmGdprErase(email, count) {
    return new Promise((resolve) => {
        const prev = shadow.activeElement ?? document.activeElement;
        const heading = t('lapis.editor.gdpr_erase_confirm_title');
        const close = (confirmed) => {
            backdrop.remove();
            if (prev?.isConnected) prev.focus({ preventScroll: true });
            resolve(confirmed);
        };

        const cancelBtn = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => close(false) }, t('lapis.editor.cancel'));
        const eraseBtn = h('button', { class: 'lp-btn lp-btn-danger', type: 'button', onclick: () => close(true) }, t('lapis.editor.gdpr_erase_all'));

        const modal = h('div', {
            class: 'lp-modal lp-modal-sm',
            role: 'alertdialog',
            'aria-modal': 'true',
            'aria-label': heading,
            'aria-describedby': 'lp-gdpr-erase-message',
        },
            h('header', { class: 'lp-panel-head' }, h('h2', {}, heading)),
            h('div', { class: 'lp-panel-body' },
                h('p', { id: 'lp-gdpr-erase-message' }, t('lapis.editor.gdpr_erase_confirm_body', { email, count })),
            ),
            h('footer', { class: 'lp-panel-foot' }, cancelBtn, eraseBtn),
        );

        modal.addEventListener('keydown', (e) => {
            if (e.key === 'Escape') {
                e.stopPropagation();
                close(false);
                return;
            }
            trapFocus(modal)(e);
        });

        const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(false); } }, modal);
        ui.append(backdrop);
        cancelBtn.focus();
    });
}

export function submissionsPanel() {
    const forms = state.forms ?? [];
    const canGdpr = Boolean(state.can?.settings);
    const body = h('div', { class: 'lp-submissions lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const gdprView = canGdpr ? h('div', { class: 'lp-gdpr', hidden: true }) : null;
    const tabs = (forms.length > 1 || canGdpr) ? h('div', { class: 'lp-tabs', role: 'tablist' }) : null;
    const more = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', hidden: true }, t('lapis.editor.earlier_entries'));
    const exportLink = h('a', { class: 'lp-btn lp-btn-secondary' }, t('lapis.editor.download_csv'));
    const retention = h('span', { class: 'lp-help', style: 'margin-right:auto' });
    let current = forms[0]?.name ?? (canGdpr ? GDPR_TAB : null);
    let offset = 0;

    const fieldsOf = (name) => formMeta[name]?.fields ?? [];
    const formTitleOf = (name) => formMeta[name]?.title ?? name;
    const formMeta = {};

    const formatDate = (utc) => new Date(String(utc).replace(' ', 'T') + 'Z').toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' });

    const setFooterForForm = (visible) => {
        retention.hidden = !visible;
        exportLink.hidden = !visible;
    };

    const show = async (name, append = false) => {
        current = name;
        if (name === GDPR_TAB && gdprView) {
            tabs?.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.form === GDPR_TAB)));
            body.hidden = true;
            more.hidden = true;
            gdprView.hidden = false;
            setFooterForForm(false);
            gdprView.querySelector('input[type="email"]')?.focus();
            return;
        }

        if (gdprView) gdprView.hidden = true;
        body.hidden = false;
        setFooterForForm(true);

        if (!append) {
            offset = 0;
            more.hidden = true;
            tabs?.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.form === name)));
            exportLink.href = `${state.prefix}/api/forms/export?form=${encodeURIComponent(name)}`;
            body.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        }

        try {
            const items = (await api(`forms/submissions?form=${encodeURIComponent(name)}&offset=${offset}`)).items;
            retention.textContent = formMeta[name] ? t('lapis.editor.submissions_deleted_after_days_days', { days: formMeta[name].retention }) : '';
            if (!append) body.replaceChildren();
            if (items.length) body.append(...items.map(renderItem));
            else if (!append) body.append(h('p', { class: 'lp-empty' }, t('lapis.editor.no_submissions_yet')));
            offset += items.length;
            more.hidden = items.length < 50 || (formMeta[name]?.total != null && offset >= formMeta[name].total);
        } catch (error) {
            toast(error.message, 'error');
            if (!append) {
                body.replaceChildren(
                    h('p', { class: 'lp-empty' }, error.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => show(name) }, t('lapis.editor.retry_now'))),
                );
            }
        }
    };

    more.addEventListener('click', () => { if (current && current !== GDPR_TAB) show(current, true); });

    const setUnread = (name, delta) => {
        const form = forms.find((f) => f.name === name);
        if (form) form.unread = Math.max(0, form.unread + delta);
        barFn?.();
        els.bar.querySelector('[data-panel="submissions"]')?.setAttribute('aria-pressed', 'true');
        els.more.setAttribute('aria-pressed', 'true');
        els.bar.classList.add('lp-open');
    };

    const formatSize = (bytes) => {
        if (bytes < 1024) return `${bytes} B`;
        if (bytes < 1024 * 1024) return `${Math.round(bytes / 1024)} kB`;
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    };

    const renderValue = (item, fieldName, value) => {
        if (typeof value === 'boolean') return h('dd', { class: 'lp-pre' }, value ? t('lapis.common.yes') : t('lapis.common.no'));
        if (value && typeof value === 'object' && typeof value.original === 'string' && typeof value.stored === 'string') {
            const href = `${state.prefix}/api/forms/${encodeURIComponent(item.form)}/submissions/${encodeURIComponent(item.id)}/file/${encodeURIComponent(fieldName)}`;
            const label = typeof value.size === 'number' ? `${value.original} (${formatSize(value.size)})` : value.original;
            return h('dd', {}, h('a', { href, download: value.original }, label));
        }
        if (typeof value === 'object' && value !== null) return h('dd', { class: 'lp-pre' }, JSON.stringify(value));
        return h('dd', { class: 'lp-pre' }, value || '–');
    };

    const renderFacts = (item) => {
        const fields = fieldsOf(item.form);
        const rows = fields.length
            ? fields.flatMap((f) => [h('dt', {}, f.label), renderValue(item, f.name, item.data[f.name])])
            : Object.entries(item.data).flatMap(([k, value]) => [h('dt', {}, k), renderValue(item, k, value)]);
        return h('dl', { class: 'lp-facts' }, ...rows);
    };

    const renderItem = (item) => {
        const dot = h('span', { class: 'lp-dot', 'aria-label': item.read ? t('lapis.editor.read') : t('lapis.editor.unread') });
        const toggleReadBtn = h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: async () => {
            try {
                await api('forms/read', { id: item.id, read: !item.read });
                item.read = !item.read;
                setUnread(item.form, item.read ? -1 : 1);
                el.replaceWith(renderItem(item));
            } catch (error) {
                toast(error.message, 'error');
            }
        } }, item.read ? t('lapis.editor.mark_as_unread') : t('lapis.editor.mark_as_read'));

        const preview = Object.values(item.data).find((v) => typeof v === 'string' && v)
            ?? Object.values(item.data).find((v) => v && typeof v === 'object' && typeof v.original === 'string')?.original
            ?? t('lapis.editor.empty');

        const el = h('details', { class: 'lp-submission' + (item.read ? '' : ' lp-unread') },
            h('summary', {},
                dot,
                h('strong', {}, String(preview).slice(0, 60)),
                h('span', { class: 'lp-type' }, formatDate(item.created_at)),
            ),
            renderFacts(item),
            h('div', { class: 'lp-actions' },
                toggleReadBtn,
                h('button', { class: 'lp-btn lp-btn-danger lp-btn-sm', type: 'button', onclick: async () => {
                    if (!confirm(t('lapis.editor.delete_submission_cannot_undone'))) return;
                    try {
                        await api('forms/delete', { id: item.id });
                        if (!item.read) setUnread(item.form, -1);
                        el.remove();
                        if (body.children.length === 0) body.append(h('p', { class: 'lp-empty' }, t('lapis.editor.no_submissions_yet')));
                    } catch (error) {
                        toast(error.message, 'error');
                    }
                } }, t('lapis.editor.delete')),
            ),
        );

        el.addEventListener('toggle', async () => {
            if (el.open && !item.read) {
                item.read = true;
                el.classList.remove('lp-unread');
                dot.setAttribute('aria-label', t('lapis.editor.read'));
                toggleReadBtn.textContent = t('lapis.editor.mark_as_unread');
                setUnread(item.form, -1);
                api('forms/read', { id: item.id, read: true }).catch(() => {});
            }
        });

        return el;
    };

    const refreshCounts = async () => {
        try {
            const data = await api('forms');
            data.items.forEach((f) => {
                formMeta[f.name] = f;
                const target = forms.find((x) => x.name === f.name);
                if (target) {
                    target.total = f.total;
                    target.unread = f.unread;
                }
            });
            barFn?.();
        } catch {
            // Non-fatal: the next open will reload counts.
        }
    };

    if (gdprView) {
        const emailInput = h('input', {
            class: 'lp-input',
            type: 'email',
            placeholder: 'name@example.com',
            'aria-label': t('lapis.common.e_mail_address'),
            required: true,
        });
        const searchBtn = h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('lapis.editor.gdpr_search'));
        const results = h('div', { class: 'lp-gdpr-results' }, h('p', { class: 'lp-help' }, t('lapis.editor.gdpr_lookup_help')));

        const renderGdprItem = (item) => h('details', { class: 'lp-submission lp-gdpr-item' },
            h('summary', {},
                h('span', { class: 'lp-tag' }, formTitleOf(item.form)),
                h('strong', {}, `#${item.id}`),
                h('span', { class: 'lp-type' }, formatDate(item.created_at)),
            ),
            renderFacts(item),
        );

        const runLookup = async (e) => {
            e.preventDefault();
            const email = emailInput.value.trim();
            if (!email) return;

            searchBtn.disabled = true;
            results.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));

            try {
                const data = await api(`gdpr?email=${encodeURIComponent(email)}`);
                const items = data.items ?? [];
                const normalized = data.email ?? email;

                if (!items.length) {
                    results.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.gdpr_no_matches', { email: normalized })));
                    return;
                }

                const exportJson = h('a', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    href: `${state.prefix}/api/gdpr/export?email=${encodeURIComponent(normalized)}&format=json`,
                }, t('lapis.editor.export_json'));

                const exportCsv = h('a', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    href: `${state.prefix}/api/gdpr/export?email=${encodeURIComponent(normalized)}&format=csv`,
                }, t('lapis.editor.export_csv'));

                const eraseBtn = h('button', {
                    class: 'lp-btn lp-btn-danger lp-btn-sm',
                    type: 'button',
                    onclick: async () => {
                        const confirmed = await confirmGdprErase(normalized, items.length);
                        if (!confirmed) return;

                        eraseBtn.disabled = true;
                        try {
                            const res = await api('gdpr/erase', { email: normalized });
                            toast(t('lapis.editor.gdpr_erased_toast', { count: res.deleted }));
                            results.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.gdpr_no_matches', { email: normalized })));
                            await refreshCounts();
                        } catch (error) {
                            toast(error.message, 'error');
                            eraseBtn.disabled = false;
                        }
                    },
                }, t('lapis.editor.gdpr_erase_all'));

                results.replaceChildren(
                    h('div', { class: 'lp-gdpr-toolbar' },
                        h('p', { class: 'lp-gdpr-summary' }, t('lapis.editor.gdpr_matches_count', { count: items.length, email: normalized })),
                        h('div', { class: 'lp-actions' }, exportJson, exportCsv, eraseBtn),
                    ),
                    h('div', { class: 'lp-list' }, ...items.map(renderGdprItem)),
                );
            } catch (error) {
                toast(error.message, 'error');
                results.replaceChildren(h('p', { class: 'lp-empty' }, error.message));
            } finally {
                searchBtn.disabled = false;
            }
        };

        const searchForm = h('form', { class: 'lp-gdpr-search', onsubmit: runLookup }, emailInput, searchBtn);
        gdprView.append(searchForm, results);
    }

    forms.forEach((f) => tabs?.append(h('button', { type: 'button', role: 'tab', 'data-form': f.name, onclick: () => show(f.name) }, f.title)));
    if (canGdpr) {
        tabs?.append(h('button', { type: 'button', role: 'tab', 'data-form': GDPR_TAB, onclick: () => show(GDPR_TAB) }, t('lapis.editor.gdpr_lookup')));
    }

    const loadForms = () => {
        body.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        api('forms').then((data) => {
            data.items.forEach((f) => { formMeta[f.name] = f; });
            if (current) show(current);
        }).catch((e) => {
            toast(e.message, 'error');
            body.replaceChildren(
                h('p', { class: 'lp-empty' }, e.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: loadForms }, t('lapis.editor.retry_now'))),
            );
        });
    };
    loadForms();

    return panelShell(t('lapis.editor.submissions'), [tabs, body, more, gdprView], [retention, exportLink], forms.length === 1 && !canGdpr ? forms[0].title : null);
}
