/**
 * Form submissions inbox panel (read/unread, CSV export, delete).
 */

import { api, h, state, t } from '../core.js';
import { els, panelShell, toast } from '../shell.js';

let barFn = null;
export function setSubmissionsBarUpdater(fn) {
    barFn = fn;
}

export function submissionsPanel() {
    const forms = state.forms ?? [];
    const body = h('div', { class: 'lp-submissions lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const tabs = forms.length > 1 ? h('div', { class: 'lp-tabs', role: 'tablist' }) : null;
    const more = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', hidden: true }, t('lapis.editor.earlier_entries'));
    const exportLink = h('a', { class: 'lp-btn lp-btn-secondary' }, t('lapis.editor.download_csv'));
    const retention = h('span', { class: 'lp-help', style: 'margin-right:auto' });
    let current = forms[0]?.name;
    let offset = 0;

    const fieldsOf = (name) => formMeta[name]?.fields ?? [];
    const formMeta = {};

    const show = async (name, append = false) => {
        current = name;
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

    more.addEventListener('click', () => { if (current) show(current, true); });

    const setUnread = (name, delta) => {
        const form = forms.find((f) => f.name === name);
        if (form) form.unread = Math.max(0, form.unread + delta);
        barFn?.();
        els.bar.querySelector('[data-panel="submissions"]')?.setAttribute('aria-pressed', 'true');
        els.more.setAttribute('aria-pressed', 'true');
        els.bar.classList.add('lp-open');
    };

    const renderItem = (item) => {
        const fields = fieldsOf(item.form);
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

        const el = h('details', { class: 'lp-submission' + (item.read ? '' : ' lp-unread') },
            h('summary', {},
                dot,
                h('strong', {}, String(Object.values(item.data).find((v) => typeof v === 'string' && v) ?? t('lapis.editor.empty')).slice(0, 60)),
                h('span', { class: 'lp-type' }, new Date(item.created_at.replace(' ', 'T') + 'Z').toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' })),
            ),
            h('dl', { class: 'lp-facts' }, ...fields.flatMap((f) => {
                const value = item.data[f.name];
                return [h('dt', {}, f.label), h('dd', { class: 'lp-pre' }, typeof value === 'boolean' ? (value ? t('lapis.common.yes') : t('lapis.common.no')) : (value || '–'))];
            })),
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

    forms.forEach((f) => tabs?.append(h('button', { type: 'button', role: 'tab', 'data-form': f.name, onclick: () => show(f.name) }, f.title)));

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

    return panelShell(t('lapis.editor.submissions'), [tabs, body, more], [retention, exportLink], forms.length === 1 ? forms[0].title : null);
}
