/**
 * Form submissions inbox panel (read/unread, CSV export, delete), admin GDPR lookup,
 * and admin visual Form Builder.
 */

import { api, field, h, icon, slugify, state, t } from '../core.js';
import { els, panelShell, shadow, toast, trapFocus, ui } from '../shell.js';

let barFn = null;
export function setSubmissionsBarUpdater(fn) {
    barFn = fn;
}

const GDPR_TAB = '__gdpr__';
const BUILDER_TAB = '__builder__';

const FIELD_TYPES = [
    'text',
    'email',
    'textarea',
    'select',
    'radio',
    'checkbox',
    'number',
    'date',
    'tel',
    'url',
];

const toFieldKey = (text) => {
    const clean = slugify(text).replace(/[^a-z0-9]+/g, '_').replace(/^_+|_+$/g, '');
    if (!clean) return '';
    return /^[a-z]/.test(clean) ? clean : `field_${clean}`;
};

const optionsToText = (options) => {
    if (!options || typeof options !== 'object') return '';
    return Object.entries(options)
        .map(([k, v]) => (k === v ? String(v) : `${k}: ${v}`))
        .join('\n');
};

const textToOptions = (text) => {
    const out = {};
    for (const rawLine of String(text ?? '').split(/\r?\n/)) {
        const line = rawLine.trim();
        if (!line) continue;
        const idx = line.indexOf(':');
        if (idx > 0) {
            const k = line.slice(0, idx).trim();
            const v = line.slice(idx + 1).trim();
            if (k && v) {
                out[k] = v;
                continue;
            }
        }
        out[line] = line;
    }
    return out;
};

const copyText = async (text) => {
    try {
        await navigator.clipboard.writeText(text);
        toast(t('lapis.editor.form_builder_copied'));
    } catch {
        toast(text);
    }
};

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
    const isAdmin = Boolean(state.can?.settings);
    const body = h('div', { class: 'lp-submissions lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const gdprView = isAdmin ? h('div', { class: 'lp-gdpr', hidden: true }) : null;
    const builderView = isAdmin ? h('div', { class: 'lp-fb', hidden: true }) : null;
    const tabs = (forms.length > 1 || isAdmin) ? h('div', { class: 'lp-tabs', role: 'tablist' }) : null;
    const more = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', hidden: true }, t('lapis.editor.earlier_entries'));
    const exportLink = h('a', { class: 'lp-btn lp-btn-secondary' }, t('lapis.editor.download_csv'));
    const retention = h('span', { class: 'lp-help', style: 'margin-right:auto' });
    let current = forms[0]?.name ?? (isAdmin ? BUILDER_TAB : null);
    let offset = 0;

    const fieldsOf = (name) => formMeta[name]?.fields ?? [];
    const formTitleOf = (name) => formMeta[name]?.title ?? name;
    const formMeta = {};

    const formatDate = (utc) => new Date(String(utc).replace(' ', 'T') + 'Z').toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' });

    const setFooterForForm = (visible) => {
        retention.hidden = !visible;
        exportLink.hidden = !visible;
    };

    const rebuildTabs = () => {
        if (!tabs) return;
        tabs.replaceChildren();
        forms.forEach((f) => tabs.append(h('button', { type: 'button', role: 'tab', 'data-form': f.name, 'aria-selected': String(current === f.name), onclick: () => show(f.name) }, f.title)));
        if (isAdmin) {
            tabs.append(h('button', { type: 'button', role: 'tab', 'data-form': BUILDER_TAB, 'aria-selected': String(current === BUILDER_TAB), onclick: () => show(BUILDER_TAB) }, t('lapis.editor.form_builder')));
            tabs.append(h('button', { type: 'button', role: 'tab', 'data-form': GDPR_TAB, 'aria-selected': String(current === GDPR_TAB), onclick: () => show(GDPR_TAB) }, t('lapis.editor.gdpr_lookup')));
        }
    };

    const show = async (name, append = false) => {
        current = name;
        if (name === GDPR_TAB && gdprView) {
            tabs?.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.form === GDPR_TAB)));
            body.hidden = true;
            more.hidden = true;
            if (builderView) builderView.hidden = true;
            gdprView.hidden = false;
            setFooterForForm(false);
            gdprView.querySelector('input[type="email"]')?.focus();
            return;
        }

        if (name === BUILDER_TAB && builderView) {
            tabs?.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.form === BUILDER_TAB)));
            body.hidden = true;
            more.hidden = true;
            if (gdprView) gdprView.hidden = true;
            builderView.hidden = false;
            setFooterForForm(false);
            loadBuilderList();
            return;
        }

        if (gdprView) gdprView.hidden = true;
        if (builderView) builderView.hidden = true;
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

    more.addEventListener('click', () => { if (current && current !== GDPR_TAB && current !== BUILDER_TAB) show(current, true); });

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
            forms.length = 0;
            Object.keys(formMeta).forEach((k) => { delete formMeta[k]; });
            data.items.forEach((f) => {
                formMeta[f.name] = f;
                forms.push({ name: f.name, title: f.title, unread: f.unread, total: f.total });
            });
            state.forms = forms;
            rebuildTabs();
            barFn?.();
        } catch {
            // Non-fatal: the next open will reload counts.
        }
    };

    // ---------- Admin Form Builder ----------
    let builderLoaded = false;

    const renderSnippetBox = (slugValue) => {
        const snippet = `<x-form name="${slugValue || 'my-form'}" />`;
        const codeEl = h('code', {}, snippet);
        const copyBtn = h('button', {
            class: 'lp-btn lp-btn-secondary lp-btn-sm',
            type: 'button',
            onclick: () => copyText(codeEl.textContent),
        }, t('lapis.editor.form_builder_copy'));
        return {
            el: h('div', { class: 'lp-fb-snippet' }, codeEl, copyBtn),
            update: (slug) => { codeEl.textContent = `<x-form name="${slug || 'my-form'}" />`; },
        };
    };

    const openBuilderEditor = (existing = null) => {
        if (!builderView) return;
        const isEdit = Boolean(existing);
        const draft = existing
            ? {
                name: existing.name,
                title: existing.title ?? '',
                submit: existing.submit ?? '',
                successText: existing.successText ?? '',
                notify: existing.notify ?? '',
                fields: (existing.fields ?? []).map((f) => ({
                    name: f.name ?? '',
                    type: f.type ?? 'text',
                    label: f.label ?? '',
                    required: Boolean(f.required),
                    help: f.help ?? '',
                    optionsText: optionsToText(f.options),
                    showWhen: f.showWhen ?? {},
                    nameTouched: true,
                })),
            }
            : {
                name: '',
                title: '',
                submit: '',
                successText: '',
                notify: '',
                fields: [
                    { name: 'name', type: 'text', label: 'Name', required: true, help: '', optionsText: '', showWhen: {}, nameTouched: true },
                    { name: 'email', type: 'email', label: 'E-mail', required: true, help: '', optionsText: '', showWhen: {}, nameTouched: true },
                ],
            };

        let slugTouched = isEdit;
        const errorBox = h('div', { class: 'lp-fb-error', role: 'alert', hidden: true });
        const snippet = renderSnippetBox(draft.name);

        const titleInput = h('input', {
            class: 'lp-input',
            type: 'text',
            value: draft.title,
            required: true,
            oninput: (e) => {
                draft.title = e.target.value;
                if (!slugTouched && !isEdit) {
                    draft.name = slugify(draft.title).replace(/\//g, '-');
                    slugInput.value = draft.name;
                    snippet.update(draft.name);
                }
            },
        });

        const slugInput = h('input', {
            class: 'lp-input',
            type: 'text',
            value: draft.name,
            disabled: isEdit,
            required: true,
            placeholder: 'event-rsvp',
            oninput: (e) => {
                slugTouched = true;
                draft.name = e.target.value;
                snippet.update(draft.name.trim());
            },
        });

        const submitInput = h('input', {
            class: 'lp-input',
            type: 'text',
            value: draft.submit,
            placeholder: t('lapis.forms.send'),
            oninput: (e) => { draft.submit = e.target.value; },
        });

        const notifyInput = h('input', {
            class: 'lp-input',
            type: 'email',
            value: draft.notify,
            placeholder: 'hello@example.com',
            oninput: (e) => { draft.notify = e.target.value; },
        });

        const successInput = h('textarea', {
            class: 'lp-textarea',
            rows: 2,
            placeholder: t('lapis.forms.have_received_message'),
            oninput: (e) => { draft.successText = e.target.value; },
        }, draft.successText);

        const fieldsList = h('div', { class: 'lp-fb-fields' });

        const renderFields = () => {
            fieldsList.replaceChildren(...draft.fields.map((item, idx) => {
                const optionsWrap = h('div', { hidden: item.type !== 'select' && item.type !== 'radio' });
                const nameInput = h('input', {
                    class: 'lp-input',
                    type: 'text',
                    value: item.name,
                    placeholder: 'full_name',
                    oninput: (e) => {
                        item.nameTouched = true;
                        item.name = e.target.value;
                    },
                });
                const labelInput = h('input', {
                    class: 'lp-input',
                    type: 'text',
                    value: item.label,
                    oninput: (e) => {
                        item.label = e.target.value;
                        if (!item.nameTouched) {
                            item.name = toFieldKey(item.label);
                            nameInput.value = item.name;
                        }
                    },
                });
                const typeSelect = h('select', {
                    class: 'lp-select',
                    onchange: (e) => {
                        item.type = e.target.value;
                        optionsWrap.hidden = item.type !== 'select' && item.type !== 'radio';
                    },
                }, ...FIELD_TYPES.map((type) => h('option', { value: type, selected: item.type === type }, t(`lapis.editor.form_builder_field_type_${type}`))));

                const requiredInput = h('input', {
                    type: 'checkbox',
                    checked: item.required,
                    onchange: (e) => { item.required = e.target.checked; },
                });

                const helpInput = h('input', {
                    class: 'lp-input',
                    type: 'text',
                    value: item.help,
                    oninput: (e) => { item.help = e.target.value; },
                });

                const optionsInput = h('textarea', {
                    class: 'lp-textarea',
                    rows: 3,
                    placeholder: 'option_a: Option A\noption_b: Option B',
                    oninput: (e) => { item.optionsText = e.target.value; },
                }, item.optionsText);
                optionsWrap.append(field(t('lapis.editor.form_builder_field_options'), optionsInput));

                const upBtn = h('button', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    type: 'button',
                    disabled: idx === 0,
                    title: t('lapis.editor.form_builder_move_up'),
                    'aria-label': t('lapis.editor.form_builder_move_up'),
                    onclick: () => {
                        if (idx === 0) return;
                        [draft.fields[idx - 1], draft.fields[idx]] = [draft.fields[idx], draft.fields[idx - 1]];
                        renderFields();
                    },
                }, icon('up'));

                const downBtn = h('button', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    type: 'button',
                    disabled: idx === draft.fields.length - 1,
                    title: t('lapis.editor.form_builder_move_down'),
                    'aria-label': t('lapis.editor.form_builder_move_down'),
                    onclick: () => {
                        if (idx === draft.fields.length - 1) return;
                        [draft.fields[idx + 1], draft.fields[idx]] = [draft.fields[idx], draft.fields[idx + 1]];
                        renderFields();
                    },
                }, icon('down'));

                const removeBtn = h('button', {
                    class: 'lp-btn lp-btn-danger lp-btn-sm',
                    type: 'button',
                    title: t('lapis.editor.form_builder_remove_field'),
                    'aria-label': t('lapis.editor.form_builder_remove_field'),
                    onclick: () => {
                        draft.fields.splice(idx, 1);
                        renderFields();
                    },
                }, icon('trash'));

                return h('div', { class: 'lp-fb-card' },
                    h('div', { class: 'lp-fb-card-head' },
                        h('span', { class: 'lp-fb-card-title' }, `#${idx + 1}`),
                        h('div', { class: 'lp-actions' }, upBtn, downBtn, removeBtn),
                    ),
                    h('div', { class: 'lp-fb-grid' },
                        field(t('lapis.editor.form_builder_field_label'), labelInput),
                        field(t('lapis.editor.form_builder_field_name'), nameInput),
                    ),
                    h('div', { class: 'lp-fb-grid' },
                        field(t('lapis.editor.form_builder_field_type'), typeSelect),
                        field(t('lapis.editor.form_builder_field_help'), helpInput),
                    ),
                    optionsWrap,
                    h('label', { class: 'lp-fb-check' }, requiredInput, t('lapis.editor.form_builder_field_required')),
                );
            }));
        };

        renderFields();

        const saveBtn = h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('lapis.editor.form_builder_save'));

        const editorForm = h('form', {
            class: 'lp-fb',
            onsubmit: async (e) => {
                e.preventDefault();
                errorBox.hidden = true;
                saveBtn.disabled = true;

                const payload = {
                    name: draft.name.trim(),
                    title: draft.title.trim(),
                    submit: draft.submit.trim() || null,
                    successText: draft.successText.trim() || null,
                    notify: draft.notify.trim() || null,
                    fields: draft.fields.map((f) => ({
                        name: f.name.trim(),
                        type: f.type,
                        label: f.label.trim(),
                        required: Boolean(f.required),
                        help: f.help.trim() || null,
                        options: f.type === 'select' || f.type === 'radio' ? textToOptions(f.optionsText) : {},
                        showWhen: f.showWhen ?? {},
                    })),
                };

                try {
                    if (isEdit) {
                        await api(`forms/definitions/${encodeURIComponent(existing.name)}`, payload);
                    } else {
                        await api('forms/definitions', payload);
                    }
                    toast(t('lapis.editor.form_builder_saved'));
                    await refreshCounts();
                    loadBuilderList(true);
                } catch (error) {
                    errorBox.textContent = error.message;
                    errorBox.hidden = false;
                    toast(error.message, 'error');
                } finally {
                    saveBtn.disabled = false;
                }
            },
        },
            h('div', { class: 'lp-fb-head' },
                h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => loadBuilderList(true) }, icon('back'), t('lapis.editor.form_builder_back')),
            ),
            errorBox,
            h('div', { class: 'lp-fb-grid' },
                field(t('lapis.editor.form_builder_title'), titleInput),
                field(t('lapis.editor.form_builder_slug'), slugInput, t('lapis.editor.form_builder_slug_help')),
            ),
            field(t('lapis.editor.form_builder_embed'), snippet.el),
            h('div', { class: 'lp-fb-grid' },
                field(t('lapis.editor.form_builder_submit_label'), submitInput),
                field(t('lapis.editor.form_builder_notify_email'), notifyInput, t('lapis.editor.form_builder_notify_help')),
            ),
            field(t('lapis.editor.form_builder_success_text'), successInput),
            h('div', { class: 'lp-fb-head' },
                h('h3', {}, t('lapis.editor.form_builder_fields')),
                h('button', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    type: 'button',
                    onclick: () => {
                        draft.fields.push({ name: '', type: 'text', label: '', required: false, help: '', optionsText: '', showWhen: {}, nameTouched: false });
                        renderFields();
                    },
                }, t('lapis.editor.form_builder_add_field')),
            ),
            fieldsList,
            h('div', { class: 'lp-actions' },
                saveBtn,
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => loadBuilderList(true) }, t('lapis.editor.cancel')),
            ),
        );

        builderView.replaceChildren(editorForm);
        titleInput.focus();
    };

    const loadBuilderList = async (force = false) => {
        if (!builderView) return;
        if (builderLoaded && !force) return;
        builderView.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));

        try {
            const data = await api('forms/definitions');
            const items = data.items ?? [];
            builderLoaded = true;

            const header = h('div', { class: 'lp-fb-head' },
                h('h3', {}, t('lapis.editor.form_builder')),
                h('button', { class: 'lp-btn lp-btn-primary lp-btn-sm', type: 'button', onclick: () => openBuilderEditor(null) }, t('lapis.editor.form_builder_new')),
            );

            if (!items.length) {
                builderView.replaceChildren(header, h('p', { class: 'lp-empty' }, t('lapis.editor.form_builder_empty')));
                return;
            }

            const list = h('div', { class: 'lp-list' }, ...items.map((def) => {
                const isCode = def.source === 'code';
                const badge = h('span', { class: 'lp-fb-badge' + (isCode ? '' : ' lp-fb-badge-custom') }, isCode ? t('lapis.editor.form_builder_code_badge') : t('lapis.editor.form_builder_custom_badge'));
                const snippetText = `<x-form name="${def.name}" />`;

                const actions = isCode
                    ? [
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => copyText(snippetText) }, t('lapis.editor.form_builder_copy')),
                    ]
                    : [
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => copyText(snippetText) }, t('lapis.editor.form_builder_copy')),
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => openBuilderEditor(def) }, t('lapis.editor.edit')),
                        h('button', {
                            class: 'lp-btn lp-btn-danger lp-btn-sm',
                            type: 'button',
                            onclick: async () => {
                                if (!confirm(t('lapis.editor.form_builder_delete_confirm', { title: def.title }))) return;
                                try {
                                    await api(`forms/definitions/${encodeURIComponent(def.name)}/delete`, {});
                                    toast(t('lapis.editor.form_builder_deleted'));
                                    await refreshCounts();
                                    loadBuilderList(true);
                                } catch (error) {
                                    toast(error.message, 'error');
                                }
                            },
                        }, t('lapis.editor.delete')),
                    ];

                return h('div', { class: 'lp-fb-row' },
                    h('div', { class: 'lp-fb-row-meta' },
                        h('div', { class: 'lp-fb-row-title' }, h('strong', {}, def.title), badge),
                        h('span', { class: 'lp-fb-row-sub' }, snippetText),
                        isCode ? h('span', { class: 'lp-help' }, t('lapis.editor.form_builder_code_readonly_help', { name: def.name })) : null,
                    ),
                    h('div', { class: 'lp-actions' }, ...actions),
                );
            }));

            builderView.replaceChildren(header, list);
        } catch (error) {
            toast(error.message, 'error');
            builderView.replaceChildren(
                h('p', { class: 'lp-empty' }, error.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => loadBuilderList(true) }, t('lapis.editor.retry_now'))),
            );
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

    rebuildTabs();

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

    return panelShell(t('lapis.editor.submissions'), [tabs, body, more, builderView, gdprView], [retention, exportLink], forms.length === 1 && !isAdmin ? forms[0].title : null);
}
