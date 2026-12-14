/**
 * Reusable field controls (settings, data records, plugin blocks) and the media picker modal.
 */

import { api, cleanPastedHtml, field, h, icon, t } from './core.js';
import { showFormatBar } from './format-bar.js';
import { autofocus, closePanel, els, panelShell, setActivePanelState, shadow, syncScrim, toast, trapFocus, ui } from './shell.js';
export { openCreateTranslationModal } from './translate-modal.js';

export function settingControl(def, value) {
    switch (def.type) {
        case 'textarea': {
            const el = h('textarea', { class: 'lp-textarea' }, value ?? '');
            return { element: el, get value() { return el.value; } };
        }
        case 'toggle': {
            const input = h('input', { type: 'checkbox', checked: Boolean(value) });
            return { element: h('label', { class: 'lp-check' }, input, def.label), get value() { return input.checked; } };
        }
        case 'select': {
            const selected = value === null || value === undefined ? '' : String(value);
            const el = h('select', { class: 'lp-select' }, Object.entries(def.options).map(([v, l]) => h('option', { value: v, selected: String(v) === selected }, l)));
            return { element: el, get value() { return el.value; } };
        }
        case 'color': {
            const picker = h('input', { type: 'color', value: value || '#000000' });
            const text = h('input', { class: 'lp-input', value: value || '' });
            picker.addEventListener('input', () => { text.value = picker.value; });
            text.addEventListener('input', () => { if (/^#[0-9a-f]{6}$/i.test(text.value)) picker.value = text.value; });
            return { element: h('div', { class: 'lp-color' }, picker, text), get value() { return text.value; } };
        }
        case 'image':
            return imageInput(value ?? '');
        case 'integer':
        case 'decimal': {
            const el = h('input', { class: 'lp-input', type: 'number', step: def.type === 'integer' ? '1' : 'any', value: value ?? '' });
            return { element: el, get value() { return el.value; } };
        }
        case 'time': {
            const el = h('input', { class: 'lp-input', type: 'time', value: value ?? '' });
            return { element: el, get value() { return el.value; } };
        }
        case 'date':
        case 'datetime': {
            const el = h('input', { class: 'lp-input', type: def.type === 'date' ? 'date' : 'datetime-local', value: def.type === 'datetime' && value ? String(value).replace(' ', 'T').slice(0, 16) : (value ?? '') });
            return { element: el, get value() { return el.value; } };
        }
        case 'richtext': {
            // Formatted text: edited with the same format bar as on the page.
            const el = h('div', { class: 'lp-input lp-richtext', contenteditable: 'true', role: 'textbox', 'aria-multiline': 'true' });
            el.innerHTML = cleanPastedHtml(value ?? '');
            el.addEventListener('focus', () => showFormatBar(el));
            el.addEventListener('paste', (event) => {
                const html = event.clipboardData?.getData('text/html');
                if (!html) return;
                event.preventDefault();
                document.execCommand('insertHTML', false, cleanPastedHtml(html));
            });
            return { element: el, get value() { return el.innerHTML; } };
        }
        case 'slug': {
            const el = h('input', { class: 'lp-input', value: value ?? '', placeholder: t('lapis.editor.automatic') });
            return { element: el, get value() { return el.value; } };
        }
        case 'list':
            return listInput(def, Array.isArray(value) ? value : []);
        default: {
            const el = h('input', { class: 'lp-input', type: ['email', 'url'].includes(def.type) ? def.type : 'text', value: value ?? '' });
            return { element: el, get value() { return el.value; } };
        }
    }
}

export function imageInput(value) {
    let current = value;
    const preview = h('div', { class: 'lp-preview' });
    const render = () => preview.replaceChildren(current ? h('img', { src: current, alt: '' }) : h('span', { class: 'lp-help', style: 'padding:18px' }, t('lapis.editor.no_image')));
    render();

    const element = h('div', { class: 'lp-field' },
        preview,
        h('div', { style: 'display:flex;gap:6px' },
            h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: async () => {
                const picked = await pickImage({ src: current, alt: '' }, { withAlt: false });
                if (picked) { current = picked.src; render(); }
            } }, icon('image'), t('lapis.editor.select')),
            h('button', { class: 'lp-btn', type: 'button', onclick: () => { current = ''; render(); } }, t('lapis.editor.remove')),
        ),
    );

    return { element, get value() { return current; } };
}

export function listInput(def, rows) {
    const keys = Object.keys(def.fields);
    const container = h('div', { class: 'lp-rows' });
    let data = rows.map((row) => ({ ...row }));
    let controls = [];

    const control = (key, value) => {
        const sub = def.fields[key];
        const c = settingControl(sub, value ?? sub.default ?? null);
        if (c.element.matches('input, textarea, select')) {
            c.element.setAttribute('aria-label', sub.label);
            if (c.element.matches('input:not([type=time], [type=checkbox])')) c.element.placeholder = sub.label;
        }
        return c;
    };
    const collect = () => { data = controls.map((row) => Object.fromEntries(keys.map((key) => [key, row[key].value]))); };
    const change = (fn, focusTarget = null) => () => {
        collect();
        fn();
        render();
        focusTarget?.();
    };

    const focusRowAction = (index, actionIdx) => () => {
        const rowsEls = container.querySelectorAll('.lp-list-row');
        const targetRow = rowsEls[index];
        if (targetRow) targetRow.querySelectorAll('.lp-row-actions button')[actionIdx]?.focus();
        else container.querySelector(':scope > button')?.focus();
    };

    const render = () => {
        controls = data.map((row) => Object.fromEntries(keys.map((key) => [key, control(key, row[key])])));
        const cols = `grid-template-columns:repeat(${keys.length},minmax(0,1fr)) auto`;
        const head = data.length
            ? h('div', { class: 'lp-list-head', style: cols }, ...keys.map((key) => h('span', { class: 'lp-label' }, def.fields[key].label)), h('span', { class: 'lp-row-actions', 'aria-hidden': 'true' }))
            : null;
        container.replaceChildren(
            head,
            ...data.map((_row, index) => h('div', { class: 'lp-list-row', style: cols },
                keys.map((key) => controls[index][key].element),
                h('span', { class: 'lp-row-actions' },
                    h('button', { class: 'lp-btn', type: 'button', title: t('lapis.editor.up'), 'aria-label': t('lapis.editor.up'), disabled: index === 0, onclick: change(() => { [data[index - 1], data[index]] = [data[index], data[index - 1]]; }, focusRowAction(index - 1, index - 1 === 0 ? 1 : 0)) }, icon('up')),
                    h('button', { class: 'lp-btn', type: 'button', title: t('lapis.editor.down'), 'aria-label': t('lapis.editor.down'), disabled: index === data.length - 1, onclick: change(() => { [data[index + 1], data[index]] = [data[index], data[index + 1]]; }, focusRowAction(index + 1, index + 1 === data.length - 1 ? 0 : 1)) }, icon('down')),
                    h('button', { class: 'lp-btn', type: 'button', title: t('lapis.editor.delete'), 'aria-label': t('lapis.editor.delete'), onclick: change(() => { data.splice(index, 1); }, focusRowAction(Math.min(index, data.length - 2), 2)) }, icon('x')),
                ),
            )),
            h('button', { class: 'lp-btn', type: 'button', style: 'justify-self:start', onclick: change(() => { data.push({}); }, () => container.querySelector('.lp-list-row:last-of-type')?.querySelector('input, select, textarea')?.focus()) }, icon('plus'), t('lapis.editor.new_row')),
        );
    };

    render();

    return { element: container, get value() { collect(); return data; } };
}

/**
 * Edits a value with settings fields in the panel frame (a plugin block type
 * declared with fields in PHP).
 */
export function fieldsPanel({ title, fields, value }) {
    return new Promise((resolve) => {
        closePanel();

        const single = typeof fields?.type === 'string';
        const entries = single ? [['', fields]] : Object.entries(fields ?? {});
        const controls = {};
        let result = null;

        const body = entries.map(([key, def]) => {
            const control = settingControl(def, (single ? value : value?.[key]) ?? def.default ?? null);
            controls[key] = control;
            if (single) return h('div', { class: 'lp-field' }, control.element, def.help ? h('p', { class: 'lp-help' }, def.help) : null);
            return def.type === 'toggle' ? h('div', { class: 'lp-field' }, control.element, def.help ? h('p', { class: 'lp-help' }, def.help) : null) : field(def.label, control.element, def.help);
        });

        const save = () => {
            result = single ? controls[''].value : Object.fromEntries(entries.map(([key]) => [key, controls[key].value]));
            closePanel();
        };

        const panel = panelShell(title, body, [
            h('span', { class: 'lp-spacer' }),
            h('button', { class: 'lp-btn lp-btn-secondary', onclick: closePanel }, t('lapis.editor.cancel')),
            h('button', { class: 'lp-btn lp-btn-primary', onclick: save }, t('lapis.editor.save')),
        ]);

        setActivePanelState('block', () => resolve(result));
        els.panel = panel;
        els.bar?.classList.add('lp-open');
        ui.append(panel);
        syncScrim();
        autofocus(panel);
    });
}

export function pickImage(current = { src: '', alt: '' }, { withAlt = true, kind = 'image', title = t('lapis.editor.choose_image'), history = null } = {}) {
    const isImageKind = kind === 'image';
    const dropPrompt = isImageKind ? t('lapis.editor.drop_image_here_click_browse') : t('lapis.editor.drop_file_here_click_browse');
    const prev = shadow.activeElement ?? document.activeElement;
    return new Promise((resolve) => {
        let selected = current.src;
        let selectedItem = null;
        let altTouched = false;
        const alt = h('input', { class: 'lp-input', value: current.alt ?? '', placeholder: t('lapis.editor.what_image_show_accessibility_seo'), oninput: () => { altTouched = true; } });
        const grid = h('div', { class: 'lp-grid', role: 'listbox', 'aria-label': title }, h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        const fileInput = h('input', { type: 'file', accept: isImageKind ? 'image/*' : '', hidden: true, multiple: true });
        let selectBtn = null;

        const close = (value) => {
            backdrop.remove();
            document.removeEventListener('keydown', onKey, true);
            resolve(value);
            if (value === null && prev?.isConnected) prev.focus({ preventScroll: true });
        };

        const confirm = () => {
            if (!selected) return;
            if (selectedItem && !selectedItem.alt && alt.value.trim()) {
                api('media/update', { id: selectedItem.id, alt: alt.value.trim() }).catch(() => {});
            }
            close({ src: selected, alt: alt.value, item: selectedItem });
        };
        const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(null); } };
        document.addEventListener('keydown', onKey, true);

        const renderGrid = (items) => {
            grid.replaceChildren(...(items.length ? items.map((item) => h('button', {
                class: 'lp-thumb' + (item.mime.startsWith('image/') ? '' : ' lp-thumb-doc'),
                type: 'button',
                role: 'option',
                title: item.name,
                'aria-label': item.name,
                'aria-selected': String(item.url === selected),
                onclick: (e) => {
                    selected = item.url;
                    selectedItem = item;
                    if (selectBtn) selectBtn.disabled = !selected;
                    if (!altTouched && item.alt) alt.value = item.alt;
                    grid.querySelectorAll('.lp-thumb').forEach((thumb) => thumb.setAttribute('aria-selected', 'false'));
                    e.currentTarget.setAttribute('aria-selected', 'true');
                },
                ondblclick: () => confirm(),
            }, item.mime.startsWith('image/')
                ? h('img', { src: item.thumb ?? item.url, alt: '', loading: 'lazy' })
                : h('span', {}, item.name.split('.').pop().toUpperCase(), h('small', {}, item.name)))) : [h('p', { class: 'lp-empty' }, isImageKind ? t('lapis.editor.no_images_uploaded_yet') : t('lapis.editor.no_documents_uploaded_yet'))]));
        };

        let items = [];
        const load = () => {
            grid.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
            return api('media?kind=' + kind).then((data) => { items = data.items; renderGrid(items); }).catch((e) => {
                toast(e.message, 'error');
                grid.replaceChildren(
                    h('p', { class: 'lp-empty' }, e.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: load }, t('lapis.editor.retry_now'))),
                );
            });
        };
        load();

        const upload = async (files) => {
            for (const file of files) {
                const data = new FormData();
                data.append('file', file);
                drop.textContent = t('lapis.editor.uploading_name', { name: file.name });

                try {
                    const result = await api('upload', data, { form: true });
                    selected = result.file.url;
                    selectedItem = result.file;
                    if (selectBtn) selectBtn.disabled = !selected;
                    items.unshift(result.file);
                } catch (error) {
                    toast(error.message, 'error');
                }
            }

            drop.textContent = dropPrompt;
            renderGrid(items);
        };

        fileInput.addEventListener('change', () => {
            const files = [...fileInput.files];
            fileInput.value = '';
            if (files.length) upload(files);
        });

        const drop = h('div', {
            class: 'lp-drop',
            role: 'button',
            tabindex: '0',
            onclick: () => fileInput.click(),
            onkeydown: (e) => {
                if (e.key === ' ') { e.preventDefault(); fileInput.click(); }
                else if (e.key === 'Enter') fileInput.click();
            },
            ondragover: (e) => { e.preventDefault(); drop.classList.add('lp-over'); },
            ondragleave: () => drop.classList.remove('lp-over'),
            ondrop: (e) => { e.preventDefault(); drop.classList.remove('lp-over'); upload([...e.dataTransfer.files]); },
        }, dropPrompt);

        selectBtn = h('button', { class: 'lp-btn lp-btn-primary', disabled: !selected, onclick: confirm }, t('lapis.editor.select'));

        const modal = h('div', { class: 'lp-modal', role: 'dialog', 'aria-modal': 'true', 'aria-label': title },
            h('header', { class: 'lp-panel-head' },
                h('h2', {}, title),
                h('span', { class: 'lp-panel-meta' }, t('lapis.editor.media_library_lower')),
                h('button', { class: 'lp-btn lp-icon-btn', type: 'button', onclick: () => close(null), title: t('lapis.editor.close'), 'aria-label': t('lapis.editor.close') }, icon('x')),
            ),
            h('div', { class: 'lp-panel-body' }, drop, fileInput, grid, withAlt ? field(t('lapis.editor.alternative_text'), alt) : null),
            h('footer', { class: 'lp-panel-foot' },
                current.src ? h('button', { class: 'lp-btn lp-btn-danger', type: 'button', onclick: () => close({ src: '', alt: '' }) }, t('lapis.editor.remove_image')) : null,
                history ? h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => { close(null); history(); } }, t('lapis.editor.earlier_versions')) : null,
                h('span', { class: 'lp-spacer' }),
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => close(null) }, t('lapis.editor.cancel')),
                selectBtn,
            ),
        );
        modal.addEventListener('keydown', trapFocus(modal));
        const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(null); } }, modal);

        ui.append(backdrop);
        autofocus(modal);
    });
}
