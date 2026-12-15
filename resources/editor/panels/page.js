/**
 * Page properties panel.
 */

import { imageInput } from '../controls.js';
import { api, field, h, icon, isMultilingual, isStaticPage, localePrefix, pageLabel, state, t, typeOptions } from '../core.js';
import { closePanel, panelShell, toast } from '../shell.js';
import { openCreateTranslationModal } from '../translate-modal.js';
import { googlePreview } from './seo-preview.js';

export function pagePanel() {
    const page = state.page;
    const title = h('input', { class: 'lp-input', value: page.title });
    const path = h('input', { class: 'lp-input', value: page.path, disabled: !state.dynamic && page.path !== undefined && isStaticPage() });
    const type = h('select', { class: 'lp-select', disabled: isStaticPage() }, typeOptions(page.type));
    const description = h('textarea', { class: 'lp-textarea', placeholder: t('lapis.editor.short_description_search_engines_sharing') }, page.description ?? '');
    const image = imageInput(page.meta?.image ?? '');
    const published = h('input', { type: 'checkbox', checked: page.status === 'published' });

    // Scheduled unpublish: local time in the input, unix seconds on the wire.
    const toLocalInput = (unix) => (unix ? new Date(unix * 1000 - new Date(unix * 1000).getTimezoneOffset() * 60000).toISOString().slice(0, 16) : '');
    const unpublishAt = h('input', { type: 'datetime-local', class: 'lp-input', value: toLocalInput(page.unpublishAt), 'aria-label': t('lapis.editor.unpublish_at') });
    const unpublishClear = h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => { unpublishAt.value = ''; } }, t('lapis.editor.cancel_schedule'));
    const unpublishField = page.id && !isStaticPage()
        ? field(t('lapis.editor.unpublish_at'), h('div', { class: 'lp-action-row' }, unpublishAt, unpublishClear), t('lapis.editor.unpublish_at_help'))
        : null;

    const meta = page.meta ?? {};
    const seoTitle = h('input', { class: 'lp-input', value: meta.seo_title ?? '', placeholder: page.title });
    const ogTitle = h('input', { class: 'lp-input', value: meta.og_title ?? '', placeholder: t('lapis.editor.if_empty_seo_title') });
    const ogDescription = h('textarea', { class: 'lp-textarea', placeholder: t('lapis.editor.if_empty_description') }, meta.og_description ?? '');
    const canonical = h('input', { class: 'lp-input', value: meta.canonical ?? '', placeholder: t('lapis.editor.if_empty_address_page') });
    const noindex = h('input', { type: 'checkbox', checked: Boolean(meta.noindex) });
    const nofollow = h('input', { type: 'checkbox', checked: Boolean(meta.nofollow) });
    const sitemapExclude = h('input', { type: 'checkbox', checked: Boolean(meta.sitemap_exclude) });
    const preview = googlePreview(() => seoTitle.value || title.value, () => description.value, page.url);
    const inMenu = h('input', { type: 'checkbox', checked: Boolean(meta.in_menu) });
    const menuLabel = h('input', { class: 'lp-input', value: meta.menu_label ?? '', placeholder: page.title, disabled: !meta.in_menu });
    inMenu.addEventListener('change', () => { menuLabel.disabled = !inMenu.checked; });
    [seoTitle, title, description].forEach((input) => input.addEventListener('input', preview.update));

    const save = async () => {
        const changes = {
            title: title.value.trim(),
            description: description.value.trim(),
            status: published.checked ? 'published' : 'draft',
            meta: {
                image: image.value,
                seo_title: seoTitle.value,
                og_title: ogTitle.value,
                og_description: ogDescription.value,
                canonical: canonical.value,
                noindex: noindex.checked,
                nofollow: nofollow.checked,
                sitemap_exclude: sitemapExclude.checked,
                in_menu: inMenu.checked,
                menu_label: menuLabel.value,
            },
        };

        if (!isStaticPage()) {
            changes.path = path.value;
            changes.type = type.value;
        }

        try {
            if (unpublishField && unpublishAt.value !== toLocalInput(page.unpublishAt)) {
                const at = unpublishAt.value ? Math.floor(new Date(unpublishAt.value).getTime() / 1000) : null;
                await api('schedule', { scope: `page:${page.id}`, at, action: 'unpublish' });
            }

            const payload = { id: page.id, path: page.path, changes };
            if (isMultilingual()) payload.locale = page.locale;
            const result = await api('page', payload);
            toast(t('lapis.editor.page_saved'));

            if (result.page.url !== location.pathname) location.href = result.page.url;
            else location.reload();
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const previewBox = h('div', { class: 'lp-preview-link', hidden: true });
    const previewLink = async () => {
        try {
            const result = await api('preview-link', { path: page.path, hours: 72 });
            const input = h('input', { class: 'lp-input', value: result.url, readonly: true, onfocus: (e) => e.target.select() });
            previewBox.replaceChildren(
                field(t('lapis.editor.preview_link'), input, t('lapis.editor.anyone_who_gets_can_open')),
                h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: async () => {
                    try { await navigator.clipboard.writeText(result.url); toast(t('lapis.editor.link_copied')); } catch { input.select(); }
                } }, t('lapis.editor.copy')),
            );
            previewBox.hidden = false;
            input.select();
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const duplicateLocale = isMultilingual() && page.exists && !isStaticPage()
        ? h('select', {
            class: 'lp-select',
            'aria-label': t('lapis.editor.duplicate_to_language'),
        }, ...Object.entries(state.locales ?? {}).map(([code, name]) =>
            h('option', { value: code, selected: code === (page.locale || state.locale) }, `${name} (${code.toUpperCase()})`),
        ))
        : null;

    const duplicate = async () => {
        try {
            const payload = duplicateLocale
                ? { id: page.id, locale: duplicateLocale.value }
                : { id: page.id };
            const result = await api('page/duplicate', payload);
            toast(t('lapis.editor.copy_made_hidden_editing_now'));
            location.href = result.page.url;
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const pageActionsSection = () => {
        const canDuplicate = page.exists && !isStaticPage();
        const canPreview = !state.notFound;
        if (!canDuplicate && !canPreview) return null;

        const duplicateBtn = canDuplicate
            ? h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: duplicate, title: t('lapis.editor.hidden_copy_page_with_content') }, t('lapis.editor.duplicate'))
            : null;
        const previewBtn = canPreview
            ? h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: previewLink, title: t('lapis.editor.link_shows_page_with_drafts') }, t('lapis.editor.preview_link'))
            : null;

        if (duplicateLocale) {
            return h('div', { class: 'lp-page-actions' },
                field(
                    t('lapis.editor.duplicate_to_language'),
                    h('div', { class: 'lp-action-row' }, duplicateLocale, duplicateBtn),
                    t('lapis.editor.hidden_copy_page_with_content'),
                ),
                previewBtn ? h('div', { class: 'lp-action-row' }, previewBtn) : null,
                previewBox,
            );
        }

        return h('div', { class: 'lp-page-actions' },
            h('div', { class: 'lp-action-row' }, duplicateBtn, previewBtn),
            previewBox,
        );
    };

    const remove = async () => {
        try {
            const result = await api('page/delete', { id: page.id });
            try {
                sessionStorage.setItem('lapis.undoTrash', JSON.stringify({
                    id: result.page?.id ?? page.id,
                    title: page.title || t('lapis.editor.untitled'),
                    url: page.url,
                }));
            } catch { /* private mode */ }
            location.href = localePrefix(page.locale);
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const translationsSection = () => {
        if (!isMultilingual() || !state.linkTranslations || state.notFound) return null;

        const currentLocale = page.locale || state.locale;
        const otherLocales = Object.entries(state.locales ?? {}).filter(([code]) => code !== currentLocale);
        if (!otherLocales.length) return null;

        const listEl = h('ul', { class: 'lp-translations' });

        const syncTranslations = (map) => {
            state.translations ??= {};
            for (const code of Object.keys(state.locales ?? {})) {
                state.translations[code] = map?.[code]
                    ? { ...map[code], exists: true }
                    : { id: null, title: null, path: null, url: localePrefix(code), status: null, exists: false };
            }
        };

        const render = () => {
            const translations = state.translations ?? {};
            listEl.replaceChildren(...otherLocales.map(([code, name]) => {
                const alt = translations[code];
                if (alt?.exists) {
                    const status = alt.status === 'published' ? 'published' : 'draft';
                    const unlinkBtn = !isStaticPage() && alt.id && page.id
                        ? h('button', {
                            class: 'lp-btn lp-btn-secondary lp-btn-sm',
                            type: 'button',
                            onclick: async (e) => {
                                const btn = e.currentTarget;
                                btn.disabled = true;
                                try {
                                    const result = await api('page/unlink', { page_id: page.id, target_id: alt.id });
                                    syncTranslations(result.translations);
                                    toast(t('lapis.editor.translation_unlinked'));
                                    render();
                                } catch (error) {
                                    toast(error.message, 'error');
                                    btn.disabled = false;
                                }
                            },
                        }, t('lapis.editor.unlink'))
                        : null;

                    return h('li', {},
                        h('span', { class: `lp-lang-dot lp-lang-dot-${status}`, 'aria-hidden': 'true' }),
                        h('span', { class: 'lp-locale-tag' }, code.toUpperCase()),
                        h('a', { class: 'lp-translations-label', href: alt.url, title: `${name} · ${alt.url}` }, alt.title || name),
                        unlinkBtn ? h('span', { class: 'lp-translations-actions' }, unlinkBtn) : null,
                    );
                }

                const linkContainer = h('div', { class: 'lp-translations-link', hidden: true });
                let loaded = false;

                const openLinkPicker = async () => {
                    if (!linkContainer.hidden) {
                        linkContainer.hidden = true;
                        return;
                    }
                    linkContainer.hidden = false;
                    if (loaded) {
                        linkContainer.querySelector('select')?.focus();
                        return;
                    }
                    linkContainer.replaceChildren(h('span', { class: 'lp-help' }, t('lapis.editor.loading')));
                    try {
                        const data = await api('pages?locale=' + encodeURIComponent(code));
                        loaded = true;
                        const candidates = (data.items ?? []).filter((item) => item.exists && !item.endpoint && !item.static && item.id && item.id !== page.id);
                        if (!candidates.length) {
                            linkContainer.replaceChildren(h('span', { class: 'lp-help' }, t('lapis.editor.no_pages_in_locale', { language: name })));
                            return;
                        }
                        const select = h('select', { class: 'lp-select lp-select-sm', 'aria-label': t('lapis.editor.choose_page_to_link') },
                            h('option', { value: '' }, t('lapis.editor.choose_page_to_link')),
                            ...candidates.map((item) => h('option', { value: String(item.id) }, `${item.title || t('lapis.editor.untitled')} (${item.url})`)),
                        );
                        const confirmBtn = h('button', {
                            class: 'lp-btn lp-btn-primary lp-btn-sm',
                            type: 'button',
                            disabled: true,
                            onclick: async () => {
                                if (!select.value) return;
                                confirmBtn.disabled = true;
                                try {
                                    const result = await api('page/link', { page_id: page.id, target_id: Number(select.value) });
                                    syncTranslations(result.translations);
                                    toast(t('lapis.editor.translation_linked'));
                                    render();
                                } catch (error) {
                                    toast(error.message, 'error');
                                    confirmBtn.disabled = false;
                                }
                            },
                        }, t('lapis.editor.link_translation'));
                        select.addEventListener('change', () => { confirmBtn.disabled = !select.value; });
                        linkContainer.replaceChildren(
                            select,
                            confirmBtn,
                            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => { linkContainer.hidden = true; } }, t('lapis.editor.cancel')),
                        );
                        select.focus();
                    } catch (error) {
                        toast(error.message, 'error');
                        linkContainer.hidden = true;
                    }
                };

                return h('li', {},
                    h('span', { class: 'lp-lang-dot lp-lang-dot-missing', 'aria-hidden': 'true' }),
                    h('span', { class: 'lp-locale-tag' }, code.toUpperCase()),
                    h('span', { class: 'lp-translations-label lp-translations-missing' }, t('lapis.editor.translation_missing')),
                    h('span', { class: 'lp-translations-actions' },
                        h('button', {
                            class: 'lp-btn lp-btn-secondary lp-btn-sm',
                            type: 'button',
                            onclick: () => openCreateTranslationModal({ targetLocale: code, sourcePage: page }),
                        }, icon('plus'), t('lapis.editor.create')),
                        !isStaticPage() && page.id
                            ? h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: openLinkPicker }, t('lapis.editor.link_page'))
                            : null,
                    ),
                    linkContainer,
                );
            }));
        };

        render();

        return h('details', { class: 'lp-details', open: true },
            h('summary', {}, t('lapis.editor.translations')),
            listEl,
        );
    };

    return panelShell(t('lapis.editor.page_properties'), [
        field(t('lapis.editor.title'), title),
        h('div', { class: 'lp-row' },
            field(t('lapis.editor.path'), h('div', { class: 'lp-input-prefix' }, h('span', {}, localePrefix(page.locale)), path), isStaticPage() ? t('lapis.editor.comes_from_file_file', { file: state.template }) : null),
            field(t('lapis.editor.type'), type),
        ),
        field(t('lapis.editor.description'), description),
        field(t('lapis.editor.sharing_image'), image.element),
        h('label', { class: 'lp-check' }, published, t('lapis.editor.public_visible_visitors')),
        unpublishField,
        h('label', { class: 'lp-check' }, inMenu, t('lapis.editor.show_in_menu')),
        field(t('lapis.editor.menu_label'), menuLabel, t('lapis.editor.if_empty_page_title_order')),
        translationsSection(),
        h('details', { class: 'lp-details', open: Boolean(meta.seo_title || meta.noindex || meta.canonical) },
            h('summary', {}, t('lapis.editor.search_engines_sharing')),
            preview.element,
            field(t('lapis.editor.seo_title'), seoTitle, t('lapis.editor.shown_in_search_results_on')),
            field(t('lapis.editor.sharing_title'), ogTitle),
            field(t('lapis.editor.sharing_text'), ogDescription),
            field(t('lapis.editor.canonical_url'), canonical, t('lapis.editor.only_if_same_content_exists')),
            h('label', { class: 'lp-check' }, noindex, t('lapis.editor.hide_from_search_engines_noindex')),
            h('label', { class: 'lp-check' }, nofollow, t('lapis.editor.search_engines_should_not_follow')),
            h('label', { class: 'lp-check' }, sitemapExclude, t('lapis.editor.leave_out_sitemap_xml')),
        ),
        pageActionsSection(),
        state.template ? h('p', { class: 'lp-help' }, t('lapis.editor.template'), ' ', h('code', {}, state.template)) : null,
    ], [
        page.exists && !isStaticPage() ? h('button', { class: 'lp-btn lp-btn-danger', onclick: remove }, icon('trash'), t('lapis.editor.delete')) : null,
        h('span', { class: 'lp-spacer' }),
        h('button', { class: 'lp-btn lp-btn-secondary', onclick: closePanel }, t('lapis.editor.cancel')),
        h('button', { class: 'lp-btn lp-btn-primary', onclick: save }, t('lapis.editor.save')),
    ], pageLabel());
}
