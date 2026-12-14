/**
 * Pages list, menu ordering, and new page creation panel.
 */

import { api, field, h, icon, isMultilingual, localePrefix, slugify, state, t, typeOptions } from '../core.js';
import { panelShell, toast } from '../shell.js';

export function pagesPanel({ create = null } = {}) {
    const multi = isMultilingual();
    const locales = Object.entries(state.locales ?? {});
    let activeLocale = state.locale;

    const list = h('div', { class: 'lp-pages lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const countMeta = h('span', {}, '');
    const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_ellipsis'), 'aria-label': t('lapis.editor.search') });
    let items = [];

    const scopedItems = () => (multi ? items.filter((p) => (p.locale || state.defaultLocale) === activeLocale) : items);

    const transPills = (p) => {
        if (!multi || !state.linkTranslations || p.endpoint) return null;
        const otherLocales = locales.filter(([code]) => code !== (p.locale || activeLocale));
        if (!otherLocales.length) return null;

        return h('span', { class: 'lp-trans-pills' }, ...otherLocales.map(([code, name]) => {
            let status = null;
            const mapped = p.translations?.[code];
            if (typeof mapped === 'string') {
                status = mapped;
            } else if (mapped && typeof mapped === 'object' && mapped.exists !== false) {
                status = mapped.status;
            } else if (p.static) {
                const staticMatch = items.find((o) => o.static && o.path === p.path && (o.locale || state.defaultLocale) === code);
                if (staticMatch) status = staticMatch.status;
            }

            const stateKey = status === 'published' ? 'published' : status === 'draft' ? 'draft' : 'missing';
            const statusLabel = stateKey === 'published'
                ? t('lapis.editor.public')
                : stateKey === 'draft'
                    ? t('lapis.editor.hidden')
                    : t('lapis.editor.translation_missing');

            return h('span', {
                class: `lp-trans-pill lp-trans-${stateKey}`,
                title: t('lapis.editor.locale_status', { language: name, status: statusLabel }),
            }, code.toUpperCase());
        }));
    };

    const renderList = () => {
        const scoped = scopedItems();
        const q = search.value.trim().toLowerCase();
        const filtered = scoped.filter((p) => !q || p.title.toLowerCase().includes(q) || p.path.includes(q));
        const row = (p) => h('a', {
            class: 'lp-page-item',
            href: p.url,
            'aria-current': p.url === location.pathname ? 'page' : null,
        },
            h('strong', {}, p.title || t('lapis.editor.untitled')),
            h('span', { class: 'lp-meta' },
                transPills(p),
                !p.endpoint && p.type && p.type !== Object.keys(state.pageTypes)[0] ? h('span', { class: 'lp-tag' }, state.pageTypes[p.type] ?? p.type) : null,
                p.endpoint ? null : h('span', { class: 'lp-badge ' + (p.status === 'published' ? 'lp-badge-published' : 'lp-badge-draft') }, p.status === 'published' ? t('lapis.editor.public') : t('lapis.editor.hidden')),
            ),
            h('small', {}, p.url),
        );
        const pages = filtered.filter((p) => !p.endpoint);
        const endpoints = filtered.filter((p) => p.endpoint);
        const emptyText = multi && !scoped.length && !q
            ? t('lapis.editor.no_pages_in_locale', { language: state.locales?.[activeLocale] ?? activeLocale })
            : t('lapis.editor.no_results');
        list.replaceChildren(...[
            ...pages.map(row),
            endpoints.length ? h('details', { class: 'lp-list-group', open: q !== '' || !pages.length },
                h('summary', {}, t('lapis.editor.files_endpoints'), h('span', { class: 'lp-type' }, String(endpoints.length))),
                ...endpoints.map(row),
            ) : null,
            filtered.length ? null : h('p', { class: 'lp-empty' }, emptyText),
        ].filter(Boolean));
        countMeta.textContent = t('lapis.editor.count_pages', { count: scoped.length });
    };

    search.addEventListener('input', renderList);

    const menuList = h('ol', { class: 'lp-menu-order' });
    const renderMenu = () => {
        const menu = scopedItems().filter((p) => p.exists && p.meta?.in_menu).sort((a, b) => (a.sort - b.sort) || a.title.localeCompare(b.title));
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

    api(multi ? 'pages?locale=all' : 'pages').then((data) => { items = data.items; renderList(); renderMenu(); }).catch((e) => toast(e.message, 'error'));

    const title = h('input', { class: 'lp-input', placeholder: t('lapis.editor.e_g_about_us') });
    const path = h('input', { class: 'lp-input', placeholder: t('lapis.editor.about_us'), value: create ?? '' });
    const type = h('select', { class: 'lp-select' }, typeOptions('page'));
    const langSelect = multi
        ? h('select', { class: 'lp-select' }, ...locales.map(([code, name]) => h('option', { value: code, selected: code === activeLocale }, `${name} (${code.toUpperCase()})`)))
        : null;
    const pathPrefixEl = h('span', {}, multi ? localePrefix(activeLocale) : '/');
    const updatePathPrefix = () => { pathPrefixEl.textContent = multi ? localePrefix(langSelect.value) : '/'; };
    langSelect?.addEventListener('change', updatePathPrefix);

    let pathTouched = Boolean(create);

    title.addEventListener('input', () => { if (!pathTouched) path.value = slugify(title.value); });
    path.addEventListener('input', () => { pathTouched = true; });

    const createPage = async () => {
        try {
            const payload = { title: title.value, path: path.value, type: type.value };
            if (multi) payload.locale = langSelect.value;
            const result = await api('pages', payload);
            location.href = result.page.url;
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const form = h('div', { class: 'lp-field', hidden: !create },
        h('div', { class: 'lp-group-title' }, t('lapis.editor.new_page')),
        field(t('lapis.editor.title'), title),
        langSelect ? field(t('lapis.editor.language'), langSelect) : null,
        h('div', { class: 'lp-row' },
            field(t('lapis.editor.path'), h('div', { class: 'lp-input-prefix' }, pathPrefixEl, path)),
            field(t('lapis.editor.type'), type),
        ),
        h('p', { class: 'lp-help' }, t('lapis.editor.new_page_stays_hidden_until')),
        h('div', { style: 'display:flex;justify-content:flex-end;gap:8px' },
            h('button', { class: 'lp-btn lp-btn-secondary', onclick: () => { form.hidden = true; } }, t('lapis.editor.cancel')),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: createPage }, t('lapis.editor.create')),
        ),
    );

    const tabs = multi ? h('div', { class: 'lp-tabs', role: 'tablist', 'aria-label': t('lapis.editor.filter_by_language') },
        ...locales.map(([code, name]) => h('button', {
            type: 'button',
            role: 'tab',
            'data-locale': code,
            'aria-selected': String(code === activeLocale),
            onclick: () => {
                activeLocale = code;
                tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.locale === code)));
                if (langSelect && form.hidden) {
                    langSelect.value = activeLocale;
                    updatePathPrefix();
                }
                renderList();
                renderMenu();
            },
        }, name)),
    ) : null;

    const panel = panelShell(t('lapis.editor.pages'), [form, tabs, search, list, menuSection], [
        h('span', { class: 'lp-spacer' }),
        h('button', {
            class: 'lp-btn lp-btn-primary',
            onclick: () => {
                if (langSelect) {
                    langSelect.value = activeLocale;
                    updatePathPrefix();
                }
                form.hidden = false;
                title.focus();
            },
        }, icon('plus'), t('lapis.editor.new_page')),
    ], countMeta);

    if (create !== null) queueMicrotask(() => title.focus());

    return panel;
}
