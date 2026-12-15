/**
 * Pages list, trash & restore, menu ordering, and new page creation panel.
 */

import { api, debounce, field, h, icon, isMultilingual, localePrefix, slugify, state, t, typeOptions } from '../core.js';
import { panelShell, toast } from '../shell.js';

export function pagesPanel({ create = null } = {}) {
    const multi = isMultilingual();
    const locales = Object.entries(state.locales ?? {});
    let activeLocale = state.locale;
    let activeView = 'pages';

    const list = h('div', { class: 'lp-pages lp-list' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    const trashList = h('ul', { class: 'lp-list lp-trash-list' });
    const trashHint = h('p', { class: 'lp-help', hidden: true }, t('lapis.editor.trash_retention_hint'));
    const countMeta = h('span', {}, '');
    const search = h('input', {
        class: 'lp-input',
        type: 'search',
        placeholder: t('lapis.editor.search_pages_content'),
        'aria-label': t('lapis.editor.search_pages_content'),
    });
    let items = [];
    let searchResults = null;
    let activeQuery = '';
    let searchSeq = 0;
    let onlyStale = false;
    let trashed = [];
    let trashCount = 0;

    const trashBadge = h('span', { class: 'lp-count lp-count-inline', hidden: true }, '0');
    const updateTrashBadge = () => {
        trashBadge.textContent = String(trashCount);
        trashBadge.hidden = trashCount === 0;
    };

    const scopedItems = (source = items) => (multi ? source.filter((p) => (p.locale || state.defaultLocale) === activeLocale) : source);

    const highlightText = (text, query) => {
        const frag = document.createDocumentFragment();
        const raw = String(text ?? '');
        if (!raw || !query) {
            frag.append(document.createTextNode(raw));
            return frag;
        }
        const lowerText = raw.toLowerCase();
        const lowerQuery = query.toLowerCase();
        let cursor = 0;
        let idx = lowerText.indexOf(lowerQuery, cursor);
        while (idx !== -1) {
            if (idx > cursor) frag.append(document.createTextNode(raw.slice(cursor, idx)));
            frag.append(h('mark', {}, raw.slice(idx, idx + query.length)));
            cursor = idx + query.length;
            idx = lowerText.indexOf(lowerQuery, cursor);
        }
        if (cursor < raw.length) frag.append(document.createTextNode(raw.slice(cursor)));
        return frag;
    };

    const transPills = (p) => {
        if (!multi || !state.linkTranslations || p.endpoint) return null;
        const otherLocales = locales.filter(([code]) => code !== (p.locale || activeLocale));
        if (!otherLocales.length) return null;

        return h('span', { class: 'lp-trans-pills' }, ...otherLocales.map(([code, name]) => {
            let status = null;
            const stale = Boolean(p.translationGroup && items.find((o) => o.translationGroup === p.translationGroup && o.locale === code)?.stale);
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

            const title = stale ? t('lapis.editor.outdated_locale_hint', { language: name }) : t('lapis.editor.locale_status', { language: name, status: statusLabel });

            return h('span', {
                class: `lp-trans-pill lp-trans-${stateKey}${stale ? ' lp-trans-stale' : ''}`,
                title,
                'aria-label': title,
            }, code.toUpperCase());
        }));
    };

    const updateMeta = () => {
        const base = searchResults !== null ? scopedItems(searchResults) : scopedItems();
        const visibleCount = onlyStale ? base.filter((p) => p.stale).length : base.length;
        countMeta.textContent = activeView === 'trash'
            ? t('lapis.editor.count_trashed', { count: trashCount })
            : t('lapis.editor.count_pages', { count: visibleCount });
    };

    const fetchSearch = async (q) => {
        const seq = ++searchSeq;
        try {
            const params = new URLSearchParams();
            params.set('q', q);
            if (multi) params.set('locale', 'all');
            const data = await api(`pages?${params.toString()}`);
            if (seq !== searchSeq) return;
            activeQuery = q;
            searchResults = data.items ?? [];
            renderList();
        } catch (error) {
            if (seq !== searchSeq) return;
            toast(error.message, 'error');
        }
    };

    const runSearch = debounce(fetchSearch, 200);

    const loadPages = async () => {
        const data = await api(multi ? 'pages?locale=all' : 'pages');
        items = data.items;
        if (typeof data.trashCount === 'number') {
            trashCount = data.trashCount;
            updateTrashBadge();
        }
        if (activeQuery) {
            await fetchSearch(activeQuery);
        } else {
            renderList();
        }
        renderMenu();
    };

    const loadTrash = async () => {
        trashList.replaceChildren(h('li', { class: 'lp-empty' }, t('lapis.editor.loading')));
        trashHint.hidden = true;
        const data = await api(multi ? 'pages?trash=1&locale=all' : 'pages?trash=1');
        trashed = data.items ?? [];
        trashCount = trashed.length;
        updateTrashBadge();
        renderTrash();
    };

    const restorePage = async (p, buttons = []) => {
        buttons.forEach((b) => { b.disabled = true; });
        try {
            await api('pages/restore', { id: p.id });
            trashed = trashed.filter((item) => item.id !== p.id);
            trashCount = Math.max(0, trashCount - 1);
            updateTrashBadge();
            await loadPages();
            if (activeView === 'trash') renderTrash();
            toast(t('lapis.editor.page_restored_sentence', { title: p.title || t('lapis.editor.untitled') }));
        } catch (error) {
            buttons.forEach((b) => { b.disabled = false; });
            toast(error.message, 'error');
        }
    };

    const purgePage = async (p, buttons = []) => {
        if (!confirm(t('lapis.editor.delete_page_permanently_cannot_undone', { title: p.title || t('lapis.editor.untitled') }))) return;
        buttons.forEach((b) => { b.disabled = true; });
        try {
            await api('pages/purge', { id: p.id });
            trashed = trashed.filter((item) => item.id !== p.id);
            trashCount = trashed.length;
            updateTrashBadge();
            renderTrash();
            toast(t('lapis.editor.permanently_deleted'));
        } catch (error) {
            buttons.forEach((b) => { b.disabled = false; });
            toast(error.message, 'error');
        }
    };

    const moveToTrash = async (p, btn) => {
        btn.disabled = true;
        try {
            const result = await api('page/delete', { id: p.id });
            const trashedPage = result.page ?? p;
            items = items.filter((item) => item.id !== p.id);
            if (searchResults !== null) {
                searchResults = searchResults.filter((item) => item.id !== p.id);
            }
            trashCount++;
            updateTrashBadge();
            renderList();
            renderMenu();
            if (activeView === 'trash') await loadTrash();
            toast(t('lapis.editor.moved_to_trash', { title: p.title || t('lapis.editor.untitled') }), 'info', {
                label: t('lapis.editor.undo'),
                run: () => restorePage(trashedPage),
            });
        } catch (error) {
            btn.disabled = false;
            toast(error.message, 'error');
        }
    };

    const renderList = () => {
        const scoped = scopedItems();
        staleChip.hidden = !multi || !items.some((p) => p.stale);
        if (staleChip.hidden) onlyStale = false;
        staleChip.setAttribute('aria-pressed', String(onlyStale));
        const q = activeQuery;
        const base = searchResults !== null ? scopedItems(searchResults) : scoped;
        const filtered = onlyStale ? base.filter((p) => p.stale) : base;
        const matchSnippet = (p) => {
            if (!q || !p.match?.snippet) return null;
            if (p.match.block === null && (p.match.snippet === p.title || p.match.snippet === p.path)) {
                return null;
            }
            return h('span', { class: 'lp-page-snippet' },
                p.match.block ? h('span', { class: 'lp-page-snippet-block' }, p.match.block) : null,
                p.match.draft ? h('span', { class: 'lp-tag lp-page-snippet-draft' }, t('lapis.editor.draft')) : null,
                h('span', { class: 'lp-page-snippet-text' }, highlightText(p.match.snippet, q)),
            );
        };
        const row = (p) => {
            const meta = h('span', { class: 'lp-meta' },
                transPills(p),
                !p.endpoint && p.type && p.type !== Object.keys(state.pageTypes)[0] ? h('span', { class: 'lp-tag' }, state.pageTypes[p.type] ?? p.type) : null,
                p.stale ? h('span', { class: 'lp-badge lp-badge-stale', title: t('lapis.editor.outdated_hint') }, t('lapis.editor.outdated')) : null,
                p.endpoint ? null : h('span', { class: 'lp-badge ' + (p.status === 'published' ? 'lp-badge-published' : 'lp-badge-draft') }, p.status === 'published' ? t('lapis.editor.public') : t('lapis.editor.hidden')),
                p.endpoint || p.status !== 'published' || !p.unpublishAt ? null : h('span', { class: 'lp-tag', title: t('lapis.editor.unpublish_at') }, t('lapis.editor.unpublish_scheduled_badge', { time: new Date(p.unpublishAt * 1000).toLocaleDateString(state.locale, { dateStyle: 'medium' }) })),
            );
            const titleText = p.title || t('lapis.editor.untitled');
            const titleEl = h('strong', {}, q ? highlightText(titleText, q) : titleText);
            const urlEl = h('small', {}, q ? highlightText(p.url, q) : p.url);
            const snippetEl = matchSnippet(p);

            if (p.exists && !p.static && !p.endpoint) {
                const delBtn = h('button', {
                    class: 'lp-btn lp-icon-btn lp-page-delete',
                    type: 'button',
                    title: t('lapis.editor.move_to_trash'),
                    'aria-label': t('lapis.editor.delete'),
                    onclick: () => moveToTrash(p, delBtn),
                }, icon('trash'));

                return h('div', {
                    class: 'lp-page-item lp-page-row',
                    'aria-current': p.url === location.pathname ? 'page' : null,
                },
                    h('a', { class: 'lp-page-link', href: p.url },
                        titleEl,
                        meta,
                        urlEl,
                        snippetEl,
                    ),
                    delBtn,
                );
            }

            return h('a', {
                class: 'lp-page-item',
                href: p.url,
                'aria-current': p.url === location.pathname ? 'page' : null,
            },
                titleEl,
                meta,
                urlEl,
                snippetEl,
            );
        };
        const pages = filtered.filter((p) => !p.endpoint);
        const endpoints = filtered.filter((p) => p.endpoint);
        const emptyText = q
            ? t('lapis.editor.no_pages_match', { query: q })
            : multi && !scoped.length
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
        updateMeta();
    };

    const renderTrash = () => {
        trashHint.hidden = trashed.length === 0;
        if (!trashed.length) {
            trashList.replaceChildren(h('li', { class: 'lp-empty' }, t('lapis.editor.trash_empty')));
            updateMeta();
            return;
        }

        const formatDate = (raw) => {
            if (!raw) return '';
            const date = new Date(raw.replace(' ', 'T') + 'Z');
            return Number.isNaN(date.getTime()) ? raw : date.toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' });
        };

        trashList.replaceChildren(...trashed.map((p) => {
            const when = formatDate(p.deleted_at ?? p.deletedAt);
            const metaLine = [
                when ? t('lapis.editor.deleted_at_time', { time: when }) : '',
                p.deletedByName ? t('lapis.editor.deleted_by_user', { user: p.deletedByName }) : '',
            ].filter(Boolean).join(' · ');

            const restoreBtn = h('button', {
                class: 'lp-btn lp-btn-secondary lp-btn-sm',
                type: 'button',
                onclick: () => restorePage(p, [restoreBtn, purgeBtn]),
            }, icon('undo'), t('lapis.editor.restore'));

            const purgeBtn = h('button', {
                class: 'lp-btn lp-btn-danger lp-btn-sm',
                type: 'button',
                onclick: () => purgePage(p, [restoreBtn, purgeBtn]),
            }, icon('trash'), t('lapis.editor.delete_permanently'));

            return h('li', {},
                h('div', { class: 'lp-trash-info' },
                    h('span', { class: 'lp-trash-title' },
                        h('strong', {}, p.title || t('lapis.editor.untitled')),
                        multi && p.locale ? h('span', { class: 'lp-locale-tag' }, p.locale.toUpperCase()) : null,
                    ),
                    h('small', {}, p.url),
                    metaLine ? h('small', {}, metaLine) : null,
                ),
                h('div', { class: 'lp-trash-actions' }, restoreBtn, purgeBtn),
            );
        }));
        updateMeta();
    };

    search.addEventListener('input', () => {
        const q = search.value.trim();
        if (!q) {
            runSearch.cancel();
            searchSeq++;
            activeQuery = '';
            searchResults = null;
            renderList();
            return;
        }
        runSearch(q);
    });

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

    loadPages().catch((e) => toast(e.message, 'error'));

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

    const localeTabs = multi ? h('div', { class: 'lp-tabs', role: 'tablist', 'aria-label': t('lapis.editor.filter_by_language') },
        ...locales.map(([code, name]) => h('button', {
            type: 'button',
            role: 'tab',
            'data-locale': code,
            'aria-selected': String(code === activeLocale),
            onclick: () => {
                activeLocale = code;
                localeTabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.locale === code)));
                if (langSelect && form.hidden) {
                    langSelect.value = activeLocale;
                    updatePathPrefix();
                }
                renderList();
                renderMenu();
            },
        }, name)),
    ) : null;

    const staleChip = h('button', {
        type: 'button',
        class: 'lp-btn lp-stale-chip',
        hidden: true,
        'aria-pressed': 'false',
        title: t('lapis.editor.outdated_hint'),
        onclick: () => { onlyStale = !onlyStale; renderList(); },
    }, t('lapis.editor.outdated'));

    const pagesContent = h('div', { class: 'lp-pages-view' }, localeTabs, search, staleChip, list, menuSection);
    const trashContent = h('div', { class: 'lp-trash-view', hidden: true }, trashHint, trashList);

    const switchView = (view) => {
        activeView = view;
        viewTabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.view === view)));
        pagesContent.hidden = view !== 'pages';
        trashContent.hidden = view !== 'trash';
        if (view === 'trash') {
            loadTrash().catch((e) => toast(e.message, 'error'));
        } else {
            updateMeta();
        }
    };

    const viewTabs = h('div', { class: 'lp-tabs', role: 'tablist', 'aria-label': t('lapis.editor.pages') },
        h('button', {
            type: 'button',
            role: 'tab',
            'data-view': 'pages',
            'aria-selected': 'true',
            onclick: () => switchView('pages'),
        }, t('lapis.editor.pages')),
        h('button', {
            type: 'button',
            role: 'tab',
            'data-view': 'trash',
            'aria-selected': 'false',
            onclick: () => switchView('trash'),
        }, t('lapis.editor.trash'), trashBadge),
    );

    const panel = panelShell(t('lapis.editor.pages'), [form, viewTabs, pagesContent, trashContent], [
        h('span', { class: 'lp-spacer' }),
        h('button', {
            class: 'lp-btn lp-btn-primary',
            onclick: () => {
                if (activeView !== 'pages') switchView('pages');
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
