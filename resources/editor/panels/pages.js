/**
 * Pages list, menu ordering, and new page creation panel.
 */

import { api, field, h, icon, slugify, state, t, typeOptions } from '../core.js';
import { panelShell, toast } from '../shell.js';

export function pagesPanel({ create = null } = {}) {
    const list = h('div', { class: 'lp-pages lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const countMeta = h('span', {}, '');
    const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_ellipsis'), 'aria-label': t('lapis.editor.search') });
    let items = [];

    const renderList = () => {
        const q = search.value.trim().toLowerCase();
        const filtered = items.filter((p) => !q || p.title.toLowerCase().includes(q) || p.path.includes(q));
        const row = (p) => h('a', {
            class: 'lp-page-item',
            href: p.url,
            'aria-current': p.url === location.pathname ? 'page' : null,
        },
            h('strong', {}, p.title || t('lapis.editor.untitled')),
            h('span', { class: 'lp-meta' },
                !p.endpoint && p.type && p.type !== Object.keys(state.pageTypes)[0] ? h('span', { class: 'lp-tag' }, state.pageTypes[p.type] ?? p.type) : null,
                p.endpoint ? null : h('span', { class: 'lp-badge ' + (p.status === 'published' ? 'lp-badge-published' : 'lp-badge-draft') }, p.status === 'published' ? t('lapis.editor.public') : t('lapis.editor.hidden')),
            ),
            h('small', {}, p.url),
        );
        const pages = filtered.filter((p) => !p.endpoint);
        const endpoints = filtered.filter((p) => p.endpoint);
        list.replaceChildren(...[
            ...pages.map(row),
            endpoints.length ? h('details', { class: 'lp-list-group', open: q !== '' || !pages.length },
                h('summary', {}, t('lapis.editor.files_endpoints'), h('span', { class: 'lp-type' }, String(endpoints.length))),
                ...endpoints.map(row),
            ) : null,
            filtered.length ? null : h('p', { class: 'lp-empty' }, t('lapis.editor.no_results')),
        ].filter(Boolean));
        countMeta.textContent = t('lapis.editor.count_pages', { count: items.length });
    };

    search.addEventListener('input', renderList);

    const menuList = h('ol', { class: 'lp-menu-order' });
    const renderMenu = () => {
        const menu = items.filter((p) => p.exists && p.meta?.in_menu).sort((a, b) => (a.sort - b.sort) || a.title.localeCompare(b.title));
        menuSection.hidden = menu.length === 0;
        const move = async (index, delta) => {
            const previousSort = menu.map((p) => p.sort);
            const order = [...menu];
            [order[index], order[index + delta]] = [order[index + delta], order[index]];
            order.forEach((p, i) => { p.sort = (i + 1) * 10; });
            renderMenu();
            try {
                await api('pages/reorder', { ids: order.map((p) => p.id) });
            } catch (error) {
                menu.forEach((p, i) => { p.sort = previousSort[i]; });
                renderMenu();
                toast(error.message, 'error');
            }
        };
        menuList.replaceChildren(...menu.map((p, i) => h('li', {},
            h('span', {}, p.meta.menu_label || p.title),
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_up'), 'aria-label': t('lapis.editor.move_up'), disabled: i === 0, onclick: () => move(i, -1) }, h('span', { 'aria-hidden': 'true' }, '↑')),
            h('button', { class: 'lp-btn lp-icon-btn', type: 'button', title: t('lapis.editor.move_down'), 'aria-label': t('lapis.editor.move_down'), disabled: i === menu.length - 1, onclick: () => move(i, 1) }, h('span', { 'aria-hidden': 'true' }, '↓')),
        )));
    };
    const menuSection = h('details', { class: 'lp-details', hidden: true }, h('summary', {}, t('lapis.editor.menu_order')), menuList);

    api('pages').then((data) => { items = data.items; renderList(); renderMenu(); }).catch((e) => toast(e.message, 'error'));

    const title = h('input', { class: 'lp-input', placeholder: t('lapis.editor.e_g_about_us') });
    const path = h('input', { class: 'lp-input', placeholder: t('lapis.editor.about_us'), value: create ?? '' });
    const type = h('select', { class: 'lp-select' }, typeOptions('page'));
    let pathTouched = Boolean(create);

    title.addEventListener('input', () => { if (!pathTouched) path.value = slugify(title.value); });
    path.addEventListener('input', () => { pathTouched = true; });

    const createPage = async () => {
        try {
            const result = await api('pages', { title: title.value, path: path.value, type: type.value });
            location.href = result.page.url;
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const form = h('div', { class: 'lp-field', hidden: !create },
        h('div', { class: 'lp-group-title' }, t('lapis.editor.new_page')),
        field(t('lapis.editor.title'), title),
        h('div', { class: 'lp-row' },
            field(t('lapis.editor.path'), h('div', { class: 'lp-input-prefix' }, h('span', {}, '/'), path)),
            field(t('lapis.editor.type'), type),
        ),
        h('p', { class: 'lp-help' }, t('lapis.editor.new_page_stays_hidden_until')),
        h('div', { style: 'display:flex;justify-content:flex-end;gap:8px' },
            h('button', { class: 'lp-btn lp-btn-secondary', onclick: () => { form.hidden = true; } }, t('lapis.editor.cancel')),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: createPage }, t('lapis.editor.create')),
        ),
    );

    const panel = panelShell(t('lapis.editor.pages'), [form, search, list, menuSection], [
        h('span', { class: 'lp-spacer' }),
        h('button', { class: 'lp-btn lp-btn-primary', onclick: () => { form.hidden = false; title.focus(); } }, icon('plus'), t('lapis.editor.new_page')),
    ], countMeta);

    if (create !== null) queueMicrotask(() => title.focus());

    return panel;
}
