/**
 * Data collections/tables CRUD panel (data/*.php).
 */

import { settingControl } from '../controls.js';
import { api, debounce, field, h, htmlToText, icon, state, t } from '../core.js';
import { autofocus, panelShell, toast } from '../shell.js';

const FILTER_TYPES = new Set(['select', 'multiselect', 'toggle', 'date', 'reference']);

// A reference's choices (id => title) sorted by title: number-like keys would otherwise come in id order.
const optionEntries = (column) => {
    const entries = Object.entries(column.options ?? {});
    return column.type === 'reference' ? entries.sort(([, a], [, b]) => String(a).localeCompare(String(b))) : entries;
};

// A picker of the target table's records, with an empty choice unless required.
const referenceControl = (column, value) => {
    const selected = value === null || value === undefined ? '' : String(value);
    const el = h('select', { class: 'lp-select' },
        column.required ? null : h('option', { value: '' }, '–'),
        ...optionEntries(column).map(([v, l]) => h('option', { value: v, selected: v === selected }, l)),
    );
    return { element: el, get value() { return el.value; } };
};

export function dataPanel() {
    const body = h('div', { class: 'lp-data' });
    const tabs = h('div', { class: 'lp-tabs', role: 'tablist' });
    const meta = h('span', {}, '');
    const foot = h('footer', { class: 'lp-panel-foot' });
    let tables = [];
    let table = null;
    let query = '';
    let filters = {};

    const hasActiveFilters = () => Object.values(filters).some((v) => (
        v && typeof v === 'object' ? Boolean(v.from || v.to) : Boolean(v)
    ));

    const valueText = (column, value) => {
        if (value === null || value === undefined || value === '') return '–';
        if (column?.type === 'toggle') return value ? t('lapis.common.yes') : t('lapis.common.no');
        if (column?.type === 'select') return column.options?.[value] ?? value;
        if (column?.type === 'reference') return column.options?.[value] ?? `#${value}`;
        if (column?.type === 'multiselect') {
            if (!Array.isArray(value) || !value.length) return '–';
            return value.map((v) => column.options?.[v] ?? v).join(', ').slice(0, 80);
        }
        if (column?.type === 'tags') {
            if (!Array.isArray(value) || !value.length) return '–';
            return value.join(', ').slice(0, 80);
        }
        if (column?.type === 'gallery') {
            if (!Array.isArray(value) || !value.length) return '–';
            return t('lapis.editor.count_images', { count: value.length });
        }
        if (column?.type === 'file') {
            const name = String(value).split('/').pop() ?? '';
            try { return decodeURIComponent(name).slice(0, 80) || '–'; } catch { return name.slice(0, 80) || '–'; }
        }
        if (column?.type === 'richtext') return htmlToText(value).slice(0, 80);
        return String(value).slice(0, 80);
    };

    const list = async () => {
        tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.table === table.name)));
        const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_ellipsis'), value: query, 'aria-label': t('lapis.editor.search') });
        const clearFilters = h('button', { class: 'lp-btn lp-btn-secondary lp-data-clear', type: 'button', hidden: !hasActiveFilters() }, icon('x'), t('lapis.editor.clear_filters'));
        const searchRow = h('div', { class: 'lp-data-search' }, search, clearFilters);
        const filterable = table.columns.filter((c) => FILTER_TYPES.has(c.type));
        const resetControls = [];
        const syncClear = () => { clearFilters.hidden = !hasActiveFilters(); };

        let page = 1;
        let loaded = [];
        let hasNext = false;

        const rows = h('ul', { class: 'lp-records lp-list' }, h('li', { class: 'lp-empty' }, t('lapis.editor.loading')));
        const more = h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', hidden: true }, t('lapis.editor.earlier_entries'));

        const renderRows = () => {
            const second = table.columns.find((c) => c.name !== table.title && ['text', 'integer', 'decimal', 'select', 'multiselect', 'tags', 'reference', 'date', 'gallery', 'file'].includes(c.type));
            const filtered = hasActiveFilters();
            const canReorder = table.sortable && !query && !filtered && !hasNext;
            const emptyText = filtered
                ? t('lapis.editor.no_records_match_filters')
                : (query ? t('lapis.editor.no_results') : t('lapis.editor.no_records_yet_add_one'));
            rows.replaceChildren(...(loaded.length ? loaded.map((record, i) => h('li', {},
                h('button', { class: 'lp-record', type: 'button', onclick: () => edit(record) },
                    h('strong', {}, valueText(null, record[table.title]) || `#${record.id}`),
                    second ? h('span', { class: 'lp-type' }, valueText(second, record[second.name])) : null,
                ),
                canReorder ? h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_up'), 'aria-label': t('lapis.editor.move_up'), disabled: i === 0, onclick: () => move(loaded, i, -1) }, h('span', { 'aria-hidden': 'true' }, '↑')) : null,
                canReorder ? h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_down'), 'aria-label': t('lapis.editor.move_down'), disabled: i === loaded.length - 1, onclick: () => move(loaded, i, 1) }, h('span', { 'aria-hidden': 'true' }, '↓')) : null,
            )) : [h('li', { class: 'lp-empty' }, emptyText)]));
        };

        const load = async (append = false) => {
            const targetPage = append ? page + 1 : 1;
            if (!append) {
                more.hidden = true;
                rows.replaceChildren(h('li', { class: 'lp-empty' }, t('lapis.editor.loading')));
            }
            const params = new URLSearchParams({ table: table.name, page: String(targetPage) });
            if (query) params.set('q', query);
            for (const col of filterable) {
                const value = filters[col.name];
                if (!value) continue;
                if (col.type === 'date' && typeof value === 'object') {
                    if (value.from) params.set(`filter[${col.name}][from]`, value.from);
                    if (value.to) params.set(`filter[${col.name}][to]`, value.to);
                } else if (typeof value === 'string') {
                    params.set(`filter[${col.name}]`, value);
                }
            }
            try {
                const data = await api(`data/records?${params}`);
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

        const filterControls = filterable.map((col) => {
            if (col.type === 'select' || col.type === 'multiselect' || col.type === 'reference') {
                const current = typeof filters[col.name] === 'string' ? filters[col.name] : '';
                const select = h('select', {
                    class: 'lp-select',
                    onchange: () => {
                        if (select.value) filters[col.name] = select.value;
                        else delete filters[col.name];
                        syncClear();
                        load(false);
                    },
                },
                    h('option', { value: '' }, t('lapis.editor.all')),
                    ...optionEntries(col).map(([v, l]) => h('option', { value: v, selected: String(v) === current }, l)),
                );
                resetControls.push(() => { select.value = ''; });
                return h('label', { class: 'lp-data-filter' }, h('span', { class: 'lp-label' }, col.label), select);
            }

            if (col.type === 'toggle') {
                const current = typeof filters[col.name] === 'string' ? filters[col.name] : '';
                const select = h('select', {
                    class: 'lp-select',
                    onchange: () => {
                        if (select.value) filters[col.name] = select.value;
                        else delete filters[col.name];
                        syncClear();
                        load(false);
                    },
                },
                    h('option', { value: '' }, t('lapis.editor.all')),
                    h('option', { value: '1', selected: current === '1' }, t('lapis.editor.yes')),
                    h('option', { value: '0', selected: current === '0' }, t('lapis.editor.no')),
                );
                resetControls.push(() => { select.value = ''; });
                return h('label', { class: 'lp-data-filter' }, h('span', { class: 'lp-label' }, col.label), select);
            }

            const range = filters[col.name] && typeof filters[col.name] === 'object' ? filters[col.name] : {};
            const groupLabelId = `lp-df-${table.name}-${col.name}`;
            const updateDate = () => {
                const next = {};
                if (from.value) next.from = from.value;
                if (to.value) next.to = to.value;
                if (next.from || next.to) filters[col.name] = next;
                else delete filters[col.name];
                syncClear();
                load(false);
            };
            const from = h('input', {
                class: 'lp-input',
                type: 'date',
                value: range.from ?? '',
                'aria-label': `${col.label}: ${t('lapis.editor.date_from')}`,
                onchange: updateDate,
            });
            const to = h('input', {
                class: 'lp-input',
                type: 'date',
                value: range.to ?? '',
                'aria-label': `${col.label}: ${t('lapis.editor.date_to')}`,
                onchange: updateDate,
            });
            resetControls.push(() => { from.value = ''; to.value = ''; });
            return h('div', { class: 'lp-data-filter lp-data-filter-date', role: 'group', 'aria-labelledby': groupLabelId },
                h('span', { class: 'lp-label', id: groupLabelId }, col.label),
                h('div', { class: 'lp-data-date-range' },
                    h('div', { class: 'lp-input-prefix' }, h('span', { 'aria-hidden': 'true' }, t('lapis.editor.date_from')), from),
                    h('div', { class: 'lp-input-prefix' }, h('span', { 'aria-hidden': 'true' }, t('lapis.editor.date_to')), to),
                ),
            );
        });

        const filterBar = filterControls.length ? h('div', { class: 'lp-data-filters' }, ...filterControls) : null;
        body.replaceChildren(...[searchRow, filterBar, rows, more].filter(Boolean));
        const picker = h('input', { type: 'file', accept: '.csv,text/csv', hidden: true, onchange: () => importCsv(picker) });
        foot.replaceChildren(
            h('a', { class: 'lp-btn lp-btn-secondary', href: `${state.prefix}/api/data/export?table=${encodeURIComponent(table.name)}` }, t('lapis.editor.export_csv')),
            h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => picker.click() }, t('lapis.editor.import_csv')),
            picker,
            h('span', { class: 'lp-spacer' }),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: () => edit(null) }, icon('plus'), t('lapis.editor.new')),
        );

        const move = async (items, i, delta) => {
            const ids = items.map((r) => r.id);
            [ids[i], ids[i + delta]] = [ids[i + delta], ids[i]];
            try { await api('data/reorder', { table: table.name, ids }); await load(false); } catch (e) { toast(e.message, 'error'); }
        };

        clearFilters.addEventListener('click', () => {
            filters = {};
            resetControls.forEach((reset) => reset());
            syncClear();
            search.focus();
            load(false);
        });
        more.addEventListener('click', () => load(true));
        search.addEventListener('input', debounce(() => { query = search.value.trim(); load(false); }, 250));
        load(false);
    };

    const importCsv = async (picker) => {
        const file = picker.files[0];
        picker.value = '';
        if (!file) return;
        const form = new FormData();
        form.append('file', file);
        try {
            const result = await api(`data/import?table=${encodeURIComponent(table.name)}`, form, { form: true });
            toast(t('lapis.editor.csv_imported', { count: result.imported }));
            list();
        } catch (error) {
            const first = error.data?.errors?.[0];
            const message = first ? Object.values(first.errors).join(' ') : '';
            toast(first ? t('lapis.editor.csv_row_error', { row: first.row, message }) : error.message, 'error');
        }
    };

    const edit = (record) => {
        const controls = {};
        const errors = {};
        const fields = table.columns.map((column) => {
            const value = record ? record[column.name] : column.default;
            const control = column.type === 'reference' ? referenceControl(column, value) : settingControl({ ...column, options: column.options ?? {} }, value);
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
            tabs.replaceChildren(...tables.map((item) => h('button', { type: 'button', role: 'tab', 'data-table': item.name, onclick: () => { table = item; query = ''; filters = {}; list(); } }, item.label)));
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
