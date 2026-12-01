/**
 * Page properties panel.
 */

import { imageInput } from '../controls.js';
import { api, field, h, icon, isStaticPage, pageLabel, state, t, typeOptions } from '../core.js';
import { closePanel, panelShell, toast } from '../shell.js';
import { googlePreview } from './seo-preview.js';

export function pagePanel() {
    const page = state.page;
    const title = h('input', { class: 'lp-input', value: page.title });
    const path = h('input', { class: 'lp-input', value: page.path, disabled: !state.dynamic && page.path !== undefined && isStaticPage() });
    const type = h('select', { class: 'lp-select', disabled: isStaticPage() }, typeOptions(page.type));
    const description = h('textarea', { class: 'lp-textarea', placeholder: t('lapis.editor.short_description_search_engines_sharing') }, page.description ?? '');
    const image = imageInput(page.meta?.image ?? '');
    const published = h('input', { type: 'checkbox', checked: page.status === 'published' });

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
            const result = await api('page', { id: page.id, path: page.path, changes });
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

    const duplicate = async () => {
        try {
            const result = await api('page/duplicate', { id: page.id });
            toast(t('lapis.editor.copy_made_hidden_editing_now'));
            location.href = result.page.url;
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const remove = async () => {
        if (!confirm(t('lapis.editor.delete_title_content_deleted_too', { title: page.title }))) return;

        try {
            await api('page/delete', { id: page.id });
            location.href = '/';
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    return panelShell(t('lapis.editor.page_properties'), [
        field(t('lapis.editor.title'), title),
        h('div', { class: 'lp-row' },
            field(t('lapis.editor.path'), h('div', { class: 'lp-input-prefix' }, h('span', {}, '/'), path), isStaticPage() ? t('lapis.editor.comes_from_file_file', { file: state.template }) : null),
            field(t('lapis.editor.type'), type),
        ),
        field(t('lapis.editor.description'), description),
        field(t('lapis.editor.sharing_image'), image.element),
        h('label', { class: 'lp-check' }, published, t('lapis.editor.public_visible_visitors')),
        h('label', { class: 'lp-check' }, inMenu, t('lapis.editor.show_in_menu')),
        field(t('lapis.editor.menu_label'), menuLabel, t('lapis.editor.if_empty_page_title_order')),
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
        previewBox,
        state.template ? h('p', { class: 'lp-help' }, t('lapis.editor.template'), ' ', h('code', {}, state.template)) : null,
    ], [
        page.exists && !isStaticPage() ? h('button', { class: 'lp-btn lp-btn-danger', onclick: remove }, icon('trash'), t('lapis.editor.delete')) : null,
        page.exists && !isStaticPage() ? h('button', { class: 'lp-btn lp-btn-secondary', onclick: duplicate, title: t('lapis.editor.hidden_copy_page_with_content') }, t('lapis.editor.duplicate')) : null,
        state.notFound ? null : h('button', { class: 'lp-btn lp-btn-secondary', onclick: previewLink, title: t('lapis.editor.link_shows_page_with_drafts') }, t('lapis.editor.preview_link')),
        h('span', { class: 'lp-spacer' }),
        h('button', { class: 'lp-btn lp-btn-secondary', onclick: closePanel }, t('lapis.editor.cancel')),
        h('button', { class: 'lp-btn lp-btn-primary', onclick: save }, t('lapis.editor.save')),
    ], pageLabel());
}
