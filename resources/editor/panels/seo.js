/**
 * SEO checks, redirects manager, and 404 log panel.
 */

import { api, h, icon, pageLabel, state, t } from '../core.js';
import { panelShell, toast } from '../shell.js';
import { googlePreview } from './seo-preview.js';

/** Checks of the page as it is in the browser now. @return list<[ok|warn|bad, text]> */
function seoChecks(duplicateTitles) {
    const checks = [];
    const title = document.title.trim();
    const desc = document.querySelector('meta[name="description"]')?.content.trim() ?? '';
    const robots = document.querySelector('meta[name="robots"]')?.content ?? '';
    const headings = [...document.querySelectorAll('h1, h2, h3, h4, h5, h6')].filter((el) => !el.closest('#lapis-editor'));
    const h1s = headings.filter((el) => el.tagName === 'H1');
    const images = [...document.images].filter((img) => !img.closest('#lapis-editor') && !img.alt.trim() && img.getAttribute('role') !== 'presentation');
    const types = [...document.querySelectorAll('script[type="application/ld+json"]')].flatMap((s) => { try { return [JSON.parse(s.textContent)['@type']]; } catch { return []; } });

    checks.push(title.length >= 30 && title.length <= 60 ? ['ok', t('lapis.editor.label_length_characters', { label: t('lapis.editor.title'), length: title.length })] : ['warn', t('lapis.editor.label_length_characters', { label: t('lapis.editor.title'), length: title.length }) + ' ' + t('lapis.editor.recommended_min_max', { min: 30, max: 60 })]);
    checks.push(!desc ? ['bad', t('lapis.editor.no_description_page_description')] : desc.length >= 70 && desc.length <= 160 ? ['ok', t('lapis.editor.label_length_characters', { label: t('lapis.editor.description'), length: desc.length })] : ['warn', t('lapis.editor.label_length_characters', { label: t('lapis.editor.description'), length: desc.length }) + ' ' + t('lapis.editor.recommended_min_max', { min: 70, max: 160 })]);
    checks.push(h1s.length === 1 ? ['ok', t('lapis.editor.exactly_one_main_heading_h1')] : ['bad', h1s.length ? t('lapis.editor.count_main_headings_h1_should', { count: h1s.length }) : t('lapis.editor.no_main_heading_h1')]);

    let previous = 0;
    const skipped = headings.find((el) => { const level = Number(el.tagName[1]); const bad = previous && level > previous + 1; previous = level; return bad; });
    checks.push(skipped ? ['warn', t('lapis.editor.heading_level_skipped_text_tag', { text: skipped.textContent.trim().slice(0, 40), tag: skipped.tagName.toLowerCase() })] : ['ok', t('lapis.editor.heading_order_fine')]);

    checks.push(images.length ? ['bad', t('lapis.editor.count_images_without_alt_text', { count: images.length }), images] : ['ok', t('lapis.editor.every_image_has_alt_text')]);
    if (robots.includes('noindex')) checks.push(['warn', state.page.status === 'published' ? t('lapis.editor.page_excluded_from_search_engines') : t('lapis.editor.hidden_page_search_engines_not')]);
    checks.push(types.length ? ['ok', t('lapis.editor.structured_data_types', { types: types.join(', ') })] : ['warn', t('lapis.editor.no_structured_data_json_ld')]);

    const duplicate = duplicateTitles.find((d) => d.title.toLowerCase() === state.page.title.toLowerCase());
    if (duplicate) checks.push(['warn', t('lapis.editor.same_title_on_count_pages', { count: duplicate.count, paths: duplicate.paths })]);

    return checks;
}

export function seoPanel() {
    const body = h('div', { class: 'lp-seo' });
    const tabs = h('div', { class: 'lp-tabs', role: 'tablist' });
    let data = { redirects: [], notFound: [], duplicateTitles: [], accessibilityChecks: [] };
    let tab = 'check';

    const show = (name) => {
        tab = name;
        tabs.querySelectorAll('button').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tab === name)));
        body.replaceChildren(...{ check: renderCheck, redirects: renderRedirects, notfound: renderNotFound }[name]());
    };

    const tabButton = (name, label) => h('button', { type: 'button', role: 'tab', 'data-tab': name, onclick: () => show(name) }, label);
    tabs.append(tabButton('check', t('lapis.editor.this_page')));
    if (state.can?.redirects) tabs.append(tabButton('redirects', t('lapis.editor.redirects')), tabButton('notfound', t('lapis.editor.n404s')));

    const renderCheckItem = ({ status, text, hint = null, details = [], action = null }) => h('li', { class: 'lp-check-' + status },
        h('span', { class: 'lp-check-mark', 'aria-hidden': 'true' }, status === 'ok' ? '✓' : status === 'warn' ? '!' : '✗'),
        h('div', { class: 'lp-check-body' },
            h('span', {}, h('span', { class: 'lp-sr-only' }, status === 'ok' ? 'OK: ' : status === 'warn' ? 'Warning: ' : 'Error: '), text),
            hint ? h('span', { class: 'lp-check-hint' }, hint) : null,
            details.length ? h('span', { class: 'lp-check-details' }, details.join(' · ')) : null,
        ),
        action,
    );

    const renderCheck = () => {
        const preview = googlePreview(() => document.title, () => document.querySelector('meta[name="description"]')?.content ?? '', location.pathname);
        const a11yChecks = Array.isArray(data.accessibilityChecks) ? data.accessibilityChecks : [];

        return [
            preview.element,
            h('h3', { class: 'lp-check-group-title' }, t('lapis.editor.seo_checks')),
            h('ul', { class: 'lp-checks' }, ...seoChecks(data.duplicateTitles).map(([status, text, images]) => renderCheckItem({
                status,
                text,
                action: images ? h('button', {
                    class: 'lp-btn lp-btn-secondary lp-btn-sm',
                    onclick: () => {
                        images[0].scrollIntoView({ block: 'center' });
                        images.forEach((img) => img.classList.add('lapis-flash'));
                        setTimeout(() => images.forEach((img) => img.classList.remove('lapis-flash')), 2000);
                    },
                }, t('lapis.editor.show')) : null,
            }))),
            a11yChecks.length
                ? [
                    h('h3', { class: 'lp-check-group-title' }, t('lapis.editor.accessibility')),
                    h('ul', { class: 'lp-checks' }, ...a11yChecks.map((check) => renderCheckItem({
                        status: check.status,
                        text: check.message,
                        hint: check.hint,
                        details: Array.isArray(check.details) ? check.details : [],
                    }))),
                ]
                : null,
            h('p', { class: 'lp-help' }, t('lapis.editor.search_sharing_settings_page_panel')),
        ];
    };

    const from = h('input', { class: 'lp-input', placeholder: t('lapis.editor.old_address'), 'aria-label': t('lapis.editor.old_address') });
    const to = h('input', { class: 'lp-input', placeholder: t('lapis.editor.new_address_https'), 'aria-label': t('lapis.editor.new_address_https'), list: 'lp-page-urls' });
    const permanent = h('select', { class: 'lp-select', 'aria-label': t('lapis.editor.type') }, h('option', { value: '301' }, t('lapis.editor.permanent_301')), h('option', { value: '302' }, t('lapis.editor.temporary_302')));

    const addRedirect = async (fromPath, toPath, status = 301) => {
        try {
            data.redirects = (await api('redirects', { from: fromPath, to: toPath, status: Number(status) })).redirects;
            data.notFound = data.notFound.filter((n) => n.path !== '/' + fromPath.replace(/^\/+/, ''));
            toast(t('lapis.editor.redirect_saved'));
            show(tab);
            return true;
        } catch (error) {
            toast(error.message, 'error');
            return false;
        }
    };

    const renderRedirects = () => [
        h('form', { class: 'lp-redirect-form', onsubmit: (e) => { e.preventDefault(); addRedirect(from.value, to.value, permanent.value).then((ok) => { if (ok) { from.value = ''; to.value = ''; } }); } },
            from, h('span', { 'aria-hidden': 'true' }, '→'), to, permanent,
            h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('lapis.editor.add')),
        ),
        data.redirects.length
            ? h('ul', { class: 'lp-redirects lp-list' }, ...data.redirects.map((r) => h('li', {},
                h('code', {}, r.from), h('span', { 'aria-hidden': 'true' }, '→'), h('code', {}, r.to),
                h('span', { class: 'lp-type' }, `${r.status}${r.auto ? ' · ' + t('lapis.editor.automatic') : ''} · ${t('lapis.editor.count_hits', { count: r.hits })}`),
                h('button', { class: 'lp-btn lp-icon-btn lp-btn-danger', type: 'button', title: t('lapis.editor.delete'), 'aria-label': t('lapis.editor.delete'), onclick: async () => {
                    if (!confirm(`${t('lapis.editor.delete')}: ${r.from}?`)) return;
                    try {
                        data.redirects = (await api('redirects/delete', { from: r.from })).redirects;
                        show(tab);
                    } catch (error) {
                        toast(error.message, 'error');
                    }
                } }, icon('trash')),
            )))
            : h('p', { class: 'lp-empty' }, t('lapis.editor.no_redirects_when_change_path')),
    ];

    const renderNotFound = () => data.notFound.length
        ? [
            h('p', { class: 'lp-help' }, t('lapis.editor.visitors_asked_these_addresses_but')),
            h('ul', { class: 'lp-redirects lp-list' }, ...data.notFound.map((n) => {
                const target = h('input', { class: 'lp-input', value: n.suggestion ?? '', placeholder: t('lapis.editor.target_placeholder'), list: 'lp-page-urls', 'aria-label': t('lapis.editor.target') });
                return h('li', {},
                    h('code', { title: n.referrer ? t('lapis.editor.from_referrer', { referrer: n.referrer }) : '' }, n.path),
                    h('span', { class: 'lp-type' }, `${n.hits}×`),
                    target,
                    h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => addRedirect(n.path, target.value) }, t('lapis.editor.redirect')),
                    h('button', { class: 'lp-btn lp-icon-btn', title: t('lapis.editor.discard'), onclick: async () => {
                        try {
                            await api('not-found/dismiss', { path: n.path });
                            data.notFound = data.notFound.filter((x) => x !== n);
                            show(tab);
                        } catch (error) {
                            toast(error.message, 'error');
                        }
                    } }, icon('x')),
                );
            })),
        ]
        : [h('p', { class: 'lp-empty' }, t('lapis.editor.no_404s_logged_what_shows'))];

    const datalist = h('datalist', { id: 'lp-page-urls' });
    api('pages').then((d) => datalist.replaceChildren(...d.items.map((p) => h('option', { value: p.url }, p.title)))).catch(() => {});
    api('seo?path=' + encodeURIComponent(location.pathname)).then((d) => { data = d; show(tab); }).catch((e) => toast(e.message, 'error'));

    show('check');

    return panelShell('SEO', [tabs, body, datalist], null, state.notFound ? location.pathname : pageLabel());
}
