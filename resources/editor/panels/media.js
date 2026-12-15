/**
 * Media library management panel (upload, search, focus point, replace, delete).
 */

import { api, debounce, field, h, icon, state, t } from '../core.js';
import { panelShell, toast, trapFocus, ui } from '../shell.js';

const fileSize = (bytes) => bytes >= 1048576
    ? `${new Intl.NumberFormat(state.locale, { maximumFractionDigits: 1 }).format(bytes / 1048576)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} kB`;

export function mediaPanel() {
    const body = h('div', { class: 'lp-media' });
    const countMeta = h('span', {}, '');
    const search = h('input', { class: 'lp-input', type: 'search', placeholder: t('lapis.editor.search_by_name_alt_text'), 'aria-label': t('lapis.editor.search_media_library') });
    const kind = h('select', { class: 'lp-select', 'aria-label': t('lapis.editor.type') },
        h('option', { value: '' }, t('lapis.editor.all_files')),
        h('option', { value: 'image' }, t('lapis.editor.images')),
        h('option', { value: 'document' }, t('lapis.editor.documents')),
    );
    const fileInput = h('input', { type: 'file', hidden: true, multiple: true });
    const grid = h('div', { class: 'lp-grid' }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    let items = [];
    let unusedOnly = false;
    let unusedCount = 0;
    let selecting = false;
    const selected = new Set(); // paths: stable across reloads, unlike the item objects

    const chip = (label, active, onclick) => h('button', { class: 'lp-chip', type: 'button', 'aria-pressed': String(active), onclick }, label);
    const chips = h('div', { class: 'lp-chips', role: 'group', 'aria-label': t('lapis.editor.media_filter') });
    const selectToggle = h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', 'aria-pressed': 'false', onclick: () => setSelecting(!selecting) });
    const bar = h('div', { class: 'lp-bulkbar', hidden: true });

    const renderChips = () => {
        chips.replaceChildren(
            chip(t('lapis.editor.all'), !unusedOnly, () => setUnused(false)),
            chip(t('lapis.editor.media_unused', { count: unusedCount }), unusedOnly, () => setUnused(true)),
        );
        selectToggle.textContent = selecting ? t('lapis.editor.done') : t('lapis.editor.select');
        selectToggle.setAttribute('aria-pressed', String(selecting));
    };

    const renderBar = () => {
        bar.hidden = !selecting;
        if (!selecting) return;
        bar.replaceChildren(
            h('span', { class: 'lp-bulk-count', 'aria-live': 'polite' }, t('lapis.editor.media_selected_count', { count: selected.size })),
            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => { items.forEach((item) => selected.add(item.path)); renderGrid(); } }, t('lapis.editor.media_select_all_visible')),
            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', disabled: !selected.size, onclick: () => { selected.clear(); renderGrid(); } }, t('lapis.editor.media_clear_selection')),
            h('button', { class: 'lp-btn lp-btn-danger lp-btn-sm', type: 'button', disabled: !selected.size, onclick: bulkDelete }, icon('trash'), t('lapis.editor.media_delete_selected', { count: selected.size })),
        );
    };

    const setUnused = (on) => { unusedOnly = on; load.flush(); };
    const setSelecting = (on) => { selecting = on; selected.clear(); renderGrid(); };

    const load = debounce(async () => {
        try {
            const params = new URLSearchParams({ q: search.value.trim(), ...(kind.value ? { kind: kind.value } : {}), ...(unusedOnly ? { unused: '1' } : {}) });
            const data = await api('media?' + params);
            items = data.items;
            unusedCount = data.unused_count;
            // A file deleted elsewhere or filtered away is no longer selectable.
            const paths = new Set(items.map((item) => item.path));
            [...selected].forEach((path) => { if (!paths.has(path)) selected.delete(path); });
            renderGrid();
        } catch (error) {
            toast(error.message, 'error');
        }
    }, 250);

    const thumbFace = (item) => (item.mime.startsWith('image/')
        ? h('img', { src: item.thumb ?? item.url, alt: selecting ? '' : item.alt, loading: 'lazy' })
        : h('span', {}, item.name.split('.').pop().toUpperCase(), h('small', {}, item.name)));

    const selectableThumb = (item) => {
        const box = h('input', {
            type: 'checkbox',
            class: 'lp-thumb-check',
            checked: selected.has(item.path),
            'aria-label': t('lapis.editor.media_select_file', { name: item.name }),
            onchange: () => {
                box.checked ? selected.add(item.path) : selected.delete(item.path);
                tile.classList.toggle('lp-thumb-selected', box.checked);
                renderBar();
            },
        });
        const tile = h('label', {
            class: 'lp-thumb lp-thumb-pick' + (item.mime.startsWith('image/') ? '' : ' lp-thumb-doc') + (selected.has(item.path) ? ' lp-thumb-selected' : ''),
            title: item.name,
        }, box, thumbFace(item));

        return tile;
    };

    const renderGrid = () => {
        countMeta.textContent = t('lapis.editor.count_files', { count: items.length });
        renderChips();
        renderBar();
        grid.replaceChildren(...(items.length ? items.map((item) => (selecting ? selectableThumb(item) : h('button', {
            class: 'lp-thumb' + (item.mime.startsWith('image/') ? '' : ' lp-thumb-doc'),
            type: 'button',
            title: item.name,
            onclick: () => showDetail(item.id),
        }, thumbFace(item)))) : [h('p', { class: 'lp-empty' }, unusedOnly && !search.value && !kind.value ? t('lapis.editor.media_no_unused') : search.value || kind.value ? t('lapis.editor.no_results') : t('lapis.editor.no_files_uploaded_yet_drop'))]));
    };

    /** Asks what to do with files in use: resolves 'unused', 'all', or null for cancel. */
    const askBulk = (used, unused) => new Promise((resolve) => {
        const prev = document.activeElement;
        const done = (choice) => { backdrop.remove(); if (prev?.isConnected) prev.focus({ preventScroll: true }); resolve(choice); };
        const heading = t('lapis.editor.media_bulk_title');
        const modal = h('div', { class: 'lp-modal lp-modal-sm', role: 'alertdialog', 'aria-modal': 'true', 'aria-label': heading, 'aria-describedby': 'lp-bulk-message', onkeydown: (e) => { if (e.key === 'Escape') { e.stopPropagation(); done(null); } } },
            h('header', { class: 'lp-panel-head' }, h('h2', {}, heading)),
            h('div', { class: 'lp-panel-body' }, h('p', { id: 'lp-bulk-message' }, t('lapis.editor.media_bulk_message', { used, unused }))),
            h('footer', { class: 'lp-panel-foot' },
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => done(null) }, t('lapis.editor.cancel')),
                h('span', { class: 'lp-spacer' }),
                unused ? h('button', { class: 'lp-btn lp-btn-primary', type: 'button', onclick: () => done('unused') }, t('lapis.editor.media_delete_unused_only', { count: unused })) : null,
                h('button', { class: 'lp-btn lp-btn-danger', type: 'button', onclick: () => done('all') }, t('lapis.editor.media_delete_all_anyway', { count: used + unused })),
            ),
        );
        modal.addEventListener('keydown', trapFocus(modal));
        const backdrop = h('div', { class: 'lp-backdrop' }, modal);
        ui.append(backdrop);
        modal.querySelector('.lp-btn-secondary').focus(); // cancel: the choice that loses nothing
    });

    const bulkDelete = async () => {
        const chosen = items.filter((item) => selected.has(item.path));
        const used = chosen.filter((item) => item.used).length;
        let force = false;
        let paths = chosen.map((item) => item.path);

        if (used) {
            const choice = await askBulk(used, chosen.length - used);
            if (!choice) return;
            if (choice === 'unused') paths = chosen.filter((item) => !item.used).map((item) => item.path);
            else force = true;
        } else if (!window.confirm(t('lapis.editor.media_bulk_title'))) return;

        try {
            const result = await api('media/bulk-delete', { paths, force });
            toast(result.skipped_count
                ? t('lapis.editor.media_bulk_deleted_skipped', { deleted: result.deleted_count, skipped: result.skipped_count })
                : t('lapis.editor.media_bulk_deleted', { count: result.deleted_count }));
            selected.clear();
            load.flush();
        } catch (error) {
            toast(error.message, 'error');
        }
    };

    const upload = async (files) => {
        for (const file of files) {
            const data = new FormData();
            data.append('file', file);
            try { await api('upload', data, { form: true }); } catch (error) { toast(error.message, 'error'); }
        }
        load.flush();
    };

    fileInput.addEventListener('change', () => { upload([...fileInput.files]); fileInput.value = ''; });
    search.addEventListener('input', load);
    kind.addEventListener('change', load.flush);

    const list = h('div', {
        class: 'lp-media-list',
        ondragover: (e) => { e.preventDefault(); list.classList.add('lp-over'); },
        ondragleave: () => list.classList.remove('lp-over'),
        ondrop: (e) => { e.preventDefault(); list.classList.remove('lp-over'); upload([...e.dataTransfer.files]); },
    }, h('div', { class: 'lp-media-tools' }, search, kind), h('div', { class: 'lp-media-filter' }, chips, selectToggle), bar, grid);

    const showDetail = async (id, bust = false) => {
        let data;
        try { data = await api('media/item?id=' + id); } catch (error) { toast(error.message, 'error'); return; }

        const { item, usages } = data;
        const isImage = item.mime.startsWith('image/') && item.mime !== 'image/svg+xml';
        const alt = h('input', { class: 'lp-input', value: item.alt, placeholder: t('lapis.editor.what_image_show') });
        const caption = h('input', { class: 'lp-input', value: item.caption, placeholder: t('lapis.editor.caption_optional') });
        let focus = [...item.focus];

        const dot = h('span', { class: 'lp-focus-dot', 'aria-hidden': 'true' });
        const placeDot = () => { dot.style.left = `${focus[0] * 100}%`; dot.style.top = `${focus[1] * 100}%`; };
        placeDot();

        const previewSrc = bust ? `${item.url}?v=${Date.now()}` : item.url;
        const preview = isImage
            ? h('div', {
                class: 'lp-focus',
                tabindex: '0',
                role: 'group',
                'aria-label': t('lapis.editor.click_focus_point'),
                title: t('lapis.editor.click_focus_point'),
                onclick: (e) => {
                    const box = e.currentTarget.getBoundingClientRect();
                    focus = [Math.min(1, Math.max(0, (e.clientX - box.left) / box.width)), Math.min(1, Math.max(0, (e.clientY - box.top) / box.height))];
                    placeDot();
                },
                onkeydown: (e) => {
                    const step = e.shiftKey ? 0.1 : 0.05;
                    if (e.key === 'ArrowLeft') focus[0] = Math.max(0, focus[0] - step);
                    else if (e.key === 'ArrowRight') focus[0] = Math.min(1, focus[0] + step);
                    else if (e.key === 'ArrowUp') focus[1] = Math.max(0, focus[1] - step);
                    else if (e.key === 'ArrowDown') focus[1] = Math.min(1, focus[1] + step);
                    else return;
                    e.preventDefault();
                    placeDot();
                },
            }, h('img', { src: previewSrc, alt: '' }), dot)
            : h('a', { class: 'lp-btn lp-btn-secondary', href: item.url, target: '_blank', rel: 'noopener' }, icon('external'), t('lapis.editor.open'));

        const replaceInput = h('input', { type: 'file', hidden: true, accept: item.mime.startsWith('image/') ? 'image/*' : '' });
        replaceInput.addEventListener('change', async () => {
            if (!replaceInput.files.length) return;
            const form = new FormData();
            form.append('id', item.id);
            form.append('file', replaceInput.files[0]);
            replaceInput.value = '';
            try {
                await api('media/replace', form, { form: true });
                toast(t('lapis.editor.file_replaced_new_one_shows'));
                showDetail(item.id, true);
            } catch (error) {
                toast(error.message, 'error');
            }
        });

        const remove = async () => {
            if (usages.length && !window.confirm(t('lapis.editor.file_used_in_count_places', { count: usages.length }))) return;
            if (!usages.length && !window.confirm(t('lapis.editor.delete_file'))) return;
            try {
                await api('media/delete', { id: item.id, force: usages.length > 0 });
                toast(t('lapis.editor.file_deleted_sentence'));
                back();
            } catch (error) {
                toast(error.message, 'error');
            }
        };

        const save = async () => {
            try {
                await api('media/update', { id: item.id, alt: alt.value, caption: caption.value, ...(isImage ? { focus_x: focus[0], focus_y: focus[1] } : {}) });
                toast(t('lapis.editor.saved'));
                back();
            } catch (error) {
                toast(error.message, 'error');
            }
        };

        const back = () => { detail.remove(); list.hidden = false; footer(false); load.flush(); };

        const detail = h('div', { class: 'lp-media-detail' },
            h('button', { class: 'lp-btn lp-btn-secondary lp-back', onclick: back }, t('lapis.editor.back_media_library')),
            preview,
            isImage ? h('p', { class: 'lp-help' }, t('lapis.editor.click_focus_point_example')) : null,
            h('dl', { class: 'lp-facts' },
                h('dt', {}, t('lapis.editor.file')), h('dd', {}, item.name),
                item.width ? h('dt', {}, t('lapis.editor.dimensions')) : null, item.width ? h('dd', {}, `${item.width} × ${item.height} px`) : null,
                h('dt', {}, t('lapis.editor.file_size')), h('dd', {}, fileSize(item.size)),
                h('dt', {}, t('lapis.editor.uploaded')), h('dd', {}, new Date(item.created_at.replace(' ', 'T') + 'Z').toLocaleDateString(state.locale, { dateStyle: 'medium' })),
            ),
            field(t('lapis.editor.alternative_text'), alt, t('lapis.editor.editor_offers_when_pick_file')),
            field(t('lapis.editor.caption'), caption),
            h('div', { class: 'lp-group-title' }, t('lapis.editor.where_used')),
            usages.length
                ? h('ul', { class: 'lp-usages' }, ...usages.map((u) => h('li', {},
                    u.url ? h('a', { href: u.url }, u.label) : h('span', {}, u.label),
                    u.draft ? h('span', { class: 'lp-badge lp-badge-draft' }, t('lapis.editor.draft')) : null,
                )))
                : h('p', { class: 'lp-help' }, t('lapis.editor.nowhere_can_delete')),
            replaceInput,
        );

        body.querySelectorAll('.lp-media-detail').forEach((old) => old.remove());
        list.hidden = true;
        body.append(detail);
        footer(true, { save, remove, replace: () => replaceInput.click() });
    };

    const foot = h('footer', { class: 'lp-panel-foot' });
    const footer = (detailOpen, actions = {}) => foot.replaceChildren(...(detailOpen
        ? [
            h('button', { class: 'lp-btn lp-btn-danger', onclick: actions.remove }, icon('trash'), t('lapis.editor.delete')),
            h('button', { class: 'lp-btn lp-btn-secondary', onclick: actions.replace }, t('lapis.editor.replace')),
            h('span', { class: 'lp-spacer' }),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: actions.save }, t('lapis.editor.save')),
        ]
        : [
            h('span', { class: 'lp-help', style: 'margin-right:auto' }, t('lapis.editor.drop_files_on_panel')),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: () => fileInput.click() }, icon('plus'), t('lapis.editor.upload')),
        ]));
    footer(false);

    body.append(list, fileInput);
    renderChips();
    load.flush();

    const panel = panelShell(t('lapis.editor.media_library'), body, null, countMeta);
    panel.append(foot);

    return panel;
}
