/**
 * Data collections/tables CRUD panel (data/*.php).
 */

import { settingControl } from '../controls.js';
import { api, debounce, field, h, htmlToText, icon, t } from '../core.js';
import { autofocus, panelShell, toast } from '../shell.js';

export function dataPanel() {
    const body = h('div', { class: 'lp-data' });
    const tabs = h('div', { class: 'lp-tabs', role: 'tablist' });
    const meta = h('span', {}, '');
    const foot = h('footer', { class: 'lp-panel-foot' });
    let tables = [];
    let table = null;
    let query = '';

    const valueText = (column, value) => {
        if (value === null || value === undefined || value === '') return '–';
        if (column?.type === 'toggle') return value ? t('lapis.common.yes') : t('lapis.common.no');
        if (column?.type === 'select') return column.options?.[value] ?? value;
        if (column?.type === 'richtext') return htmlToText(value).slice(0, 80);
        return String(value).slice(0, 80);
    };

    const list = async () => {
        tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.table === table.name)));
        const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_ellipsis'), value: query, 'aria-label': t('lapis.editor.search') });
        const rows = h('ul', { class: 'lp-records lp-list' }, h('li', { class: 'lp-empty' }, t('lapis.editor.loading')));
        const more = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', hidden: true }, t('lapis.editor.earlier_entries'));
        body.replaceChildren(search, rows, more);
        foot.replaceChildren(h('span', { class: 'lp-spacer' }), h('button', { class: 'lp-btn lp-btn-primary', onclick: () => edit(null) }, icon('plus'), t('lapis.editor.new')));

        let page = 1;
        let loaded = [];
        let hasNext = false;

        const renderRows = () => {
            const second = table.columns.find((c) => c.name !== table.title && ['text', 'integer', 'decimal', 'select', 'date'].includes(c.type));
            const canReorder = table.sortable && !query && !hasNext;
            rows.replaceChildren(...(loaded.length ? loaded.map((record, i) => h('li', {},
                h('button', { class: 'lp-record', type: 'button', onclick: () => edit(record) },
                    h('strong', {}, valueText(null, record[table.title]) || `#${record.id}`),
                    second ? h('span', { class: 'lp-type' }, valueText(second, record[second.name])) : null,
                ),
                canReorder ? h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_up'), 'aria-label': t('lapis.editor.move_up'), disabled: i === 0, onclick: () => move(loaded, i, -1) }, h('span', { 'aria-hidden': 'true' }, '↑')) : null,
                canReorder ? h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_down'), 'aria-label': t('lapis.editor.move_down'), disabled: i === loaded.length - 1, onclick: () => move(loaded, i, 1) }, h('span', { 'aria-hidden': 'true' }, '↓')) : null,
            )) : [h('li', { class: 'lp-empty' }, query ? t('lapis.editor.no_results') : t('lapis.editor.no_records_yet_add_one'))]));
        };

        const load = async (append = false) => {
            const targetPage = append ? page + 1 : 1;
            if (!append) {
                more.hidden = true;
                rows.replaceChildren(h('li', { class: 'lp-empty' }, t('lapis.editor.loading')));
            }
            try {
                const data = await api(`data/records?table=${encodeURIComponent(table.name)}&q=${encodeURIComponent(query)}&page=${targetPage}`);
                page = data.pagination.current_page ?? targetPage;
                hasNext = Boolean(data.pagination.has_next);
                loaded = append ? [...loaded, ...data.data] : [...data.data];
                meta.textContent = t('lapis.editor.count_records', { count: data.pagination.total_items });
                more.hidden = !hasNext;
                renderRows();
            } catch (error) {
                toast(error.message, 'error');
                if (!append) {
                    rows.replaceChildren(
                        h('li', { class: 'lp-empty' }, error.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => load(false) }, t('lapis.editor.retry_now'))),
                    );
                }
            }
        };

        const move = async (items, i, delta) => {
            const ids = items.map((r) => r.id);
            [ids[i], ids[i + delta]] = [ids[i + delta], ids[i]];
            try { await api('data/reorder', { table: table.name, ids }); await load(false); } catch (e) { toast(e.message, 'error'); }
        };

        more.addEventListener('click', () => load(true));
        search.addEventListener('input', debounce(() => { query = search.value.trim(); load(false); }, 250));
        load(false);
    };

    const edit = (record) => {
        const controls = {};
        const errors = {};
        const fields = table.columns.map((column) => {
            const control = settingControl({ ...column, options: column.options ?? {} }, record ? record[column.name] : column.default);
            controls[column.name] = control;
            const errId = `lp-data-err-${column.name}`;
            errors[column.name] = h('small', { class: 'lp-field-error', id: errId, hidden: true });
            const label = column.label + (column.required ? ' *' : '');
            if (column.type === 'toggle') return h('div', { class: 'lp-field' }, control.element, errors[column.name]);
            const wrap = field(label, control.element, column.help);
            wrap.append(errors[column.name]);
            return wrap;
        });

        const save = async () => {
            const values = {};
            for (const [name, control] of Object.entries(controls)) {
                values[name] = control.value;
                const input = control.element.matches?.('input, select, textarea') ? control.element : control.element.querySelector?.('input, select, textarea');
                input?.removeAttribute('aria-invalid');
            }
            Object.values(errors).forEach((e) => { e.hidden = true; });

            try {
                await api('data/save', { table: table.name, ...(record ? { id: record.id } : {}), values });
                toast(record ? t('lapis.editor.saved') : t('lapis.editor.created'));
                list();
            } catch (error) {
                for (const [name, message] of Object.entries(error.data?.errors ?? {})) {
                    if (errors[name]) {
                        errors[name].textContent = message;
                        errors[name].hidden = false;
                        const el = controls[name]?.element;
                        const input = el?.matches?.('input, select, textarea') ? el : el?.querySelector?.('input, select, textarea');
                        if (input) {
                            input.setAttribute('aria-invalid', 'true');
                            const described = [input.getAttribute('aria-describedby'), errors[name].id].filter(Boolean);
                            input.setAttribute('aria-describedby', [...new Set(described)].join(' '));
                        }
                    }
                }
                toast(error.message, 'error');
            }
        };

        const remove = async () => {
            if (!confirm(t('lapis.editor.delete_record_cannot_undone'))) return;
            try { await api('data/delete', { table: table.name, id: record.id }); toast(t('lapis.editor.deleted')); list(); } catch (e) { toast(e.message, 'error'); }
        };

        body.replaceChildren(h('button', { class: 'lp-btn lp-btn-secondary lp-back', onclick: list }, t('lapis.editor.back_list')), ...fields);
        foot.replaceChildren(
            record ? h('button', { class: 'lp-btn lp-btn-danger', onclick: remove }, icon('trash'), t('lapis.editor.delete')) : null,
            h('span', { class: 'lp-spacer' }),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: save }, record ? t('lapis.editor.save') : t('lapis.editor.create')),
        );
        autofocus(body);
    };

    const loadTables = () => {
        body.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        api('data').then((data) => {
            tables = data.items;
            tabs.replaceChildren(...tables.map((item) => h('button', { type: 'button', role: 'tab', 'data-table': item.name, onclick: () => { table = item; query = ''; list(); } }, item.label)));
            tabs.hidden = tables.length < 2;
            const section = location.pathname.split('/').filter(Boolean)[0] ?? '';
            table = tables.find((item) => item.name === section) ?? tables[0];
            if (table) list();
            else body.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.no_records_yet_add_one')));
        }).catch((e) => {
            toast(e.message, 'error');
            body.replaceChildren(
                h('p', { class: 'lp-empty' }, e.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: loadTables }, t('lapis.editor.retry_now'))),
            );
        });
    };
    loadTables();

    const panel = panelShell(t('lapis.editor.data'), [tabs, body], null, meta);
    panel.append(foot);
    return panel;
}
