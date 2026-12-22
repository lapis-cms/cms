/**
 * Crop & rotate of one image block: quarter turns, then a rectangle of the
 * turned image. Only this placement changes (the block value's rotate and
 * crop): the server makes the variant, the upload stays as it is.
 */
import { h, icon, t } from './core.js';
import { autofocus, shadow, trapFocus, ui } from './shell.js';

/** The smallest crop side, as a share of the image (Lapis\Media\Placement::MIN_CROP). */
const MIN = 0.05;
const STEP = 0.01;
const FULL = Object.freeze({ x: 0, y: 0, w: 1, h: 1 });
const PRESETS = [[null, null], ['16:9', 16 / 9], ['4:3', 4 / 3], ['1:1', 1]];
const HANDLES = ['nw', 'n', 'ne', 'e', 'se', 's', 'sw', 'w'];
const clamp = (n, lo, hi) => Math.min(Math.max(n, lo), hi);
const round = (n) => Math.round(n * 1000) / 1000;

/** Uploaded raster images only: SVGs and template assets are shown as they are. */
export const canCrop = (src) => typeof src === 'string' && src.startsWith('/uploads/') && !/\.svg(?:$|[?#])/i.test(src);

/** "440x528 cover" → its ratio; null for one side only, contain, or a named size (unknown here). */
export function placeRatio(size) {
    const m = /^(\d+)x(\d+)(?:\s+(\w+))?$/.exec(size ?? '');

    return m && m[3] !== 'contain' ? { ratio: m[1] / m[2], label: `${m[1]}:${m[2]}` } : null;
}

/** Resolves { rotate, crop } (crop null for the whole image), or null when cancelled. */
export function cropImage(value, place = null) {
    const prev = shadow.activeElement ?? document.activeElement;

    return new Promise((resolve) => {
        const img = new Image();
        let rotate = value.rotate ?? 0;
        let rect = { ...(value.crop ?? FULL) };
        let ratio = place?.ratio ?? null;
        let aspect = 1; // width / height of the turned image
        let drag = null;

        const canvas = h('canvas', { class: 'lp-crop-canvas', 'aria-hidden': 'true' });
        const box = h('div', { class: 'lp-crop-box', tabindex: '0', role: 'group', 'aria-label': t('lapis.editor.crop_area_keys') },
            HANDLES.map((d) => h('span', { class: `lp-crop-handle lp-crop-${d}`, 'data-handle': d })));
        const stage = h('div', { class: 'lp-crop-stage' }, canvas, box);

        const show = () => {
            Object.assign(box.style, { left: `${rect.x * 100}%`, top: `${rect.y * 100}%`, width: `${rect.w * 100}%`, height: `${rect.h * 100}%` });
            box.classList.toggle('lp-crop-locked', ratio !== null);
        };

        /** The largest box of the locked ratio inside the current one, around its centre. */
        const fit = () => {
            if (ratio === null) return;
            let w = rect.w;
            let hgt = (w * aspect) / ratio;
            if (hgt > rect.h) { hgt = rect.h; w = (hgt * ratio) / aspect; }
            const cx = rect.x + rect.w / 2;
            const cy = rect.y + rect.h / 2;
            rect = { x: clamp(cx - w / 2, 0, 1 - w), y: clamp(cy - hgt / 2, 0, 1 - hgt), w, h: hgt };
        };

        const draw = () => {
            if (!img.naturalWidth) return;
            const turned = rotate % 180 !== 0;
            const W = turned ? img.naturalHeight : img.naturalWidth;
            const H = turned ? img.naturalWidth : img.naturalHeight;
            const scale = Math.min(1, 640 / W, 420 / H);
            canvas.width = Math.max(1, Math.round(W * scale));
            canvas.height = Math.max(1, Math.round(H * scale));
            const c = canvas.getContext('2d');
            c.translate(canvas.width / 2, canvas.height / 2);
            c.rotate((rotate * Math.PI) / 180);
            c.drawImage(img, (-img.naturalWidth * scale) / 2, (-img.naturalHeight * scale) / 2, img.naturalWidth * scale, img.naturalHeight * scale);
            aspect = W / H;
            fit();
            show();
        };

        /** The box after moving it or pulling a handle by dx, dy (shares of the image), kept inside the image. */
        const moved = (s, handle, dx, dy) => {
            if (handle === 'move') return { ...s, x: clamp(s.x + dx, 0, 1 - s.w), y: clamp(s.y + dy, 0, 1 - s.h) };
            const right = s.x + s.w;
            const bottom = s.y + s.h;
            let { x, y, w, h: hgt } = s;
            if (handle.includes('e')) w = clamp(s.w + dx, MIN, 1 - s.x);
            if (handle.includes('w')) { x = clamp(s.x + dx, 0, right - MIN); w = right - x; }
            if (handle.includes('s')) hgt = clamp(s.h + dy, MIN, 1 - s.y);
            if (handle.includes('n')) { y = clamp(s.y + dy, 0, bottom - MIN); hgt = bottom - y; }
            if (ratio === null) return { x, y, w, h: hgt };

            // Locked (corners only): the width leads, the opposite corner stays put.
            const maxH = handle.includes('n') ? bottom : 1 - s.y;
            w = Math.max(w, MIN, (MIN * ratio) / aspect);
            hgt = (w * aspect) / ratio;
            if (hgt > maxH) { hgt = maxH; w = (hgt * ratio) / aspect; }

            return { x: handle.includes('w') ? right - w : s.x, y: handle.includes('n') ? bottom - hgt : s.y, w, h: hgt };
        };

        box.addEventListener('pointerdown', (e) => {
            e.preventDefault();
            box.focus({ preventScroll: true });
            box.setPointerCapture(e.pointerId);
            drag = { handle: e.target.dataset.handle ?? 'move', x: e.clientX, y: e.clientY, start: { ...rect }, bounds: stage.getBoundingClientRect() };
        });
        box.addEventListener('pointermove', (e) => {
            if (!drag) return;
            rect = moved(drag.start, drag.handle, (e.clientX - drag.x) / drag.bounds.width, (e.clientY - drag.y) / drag.bounds.height);
            show();
        });
        const drop = () => { drag = null; };
        box.addEventListener('pointerup', drop);
        box.addEventListener('pointercancel', drop);
        box.addEventListener('keydown', (e) => {
            const d = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[e.key];
            if (!d) return;
            e.preventDefault();
            // Shift resizes from the bottom right corner; with a locked ratio up and down resize too.
            const dx = (e.shiftKey && ratio !== null ? d[0] || -d[1] : d[0]) * STEP;
            rect = moved(rect, e.shiftKey ? 'se' : 'move', dx, d[1] * STEP);
            show();
        });

        /** A quarter turn; the box turns with the image. */
        const turn = (clockwise) => {
            const { x, y, w, h: hgt } = rect;
            rect = clockwise ? { x: 1 - y - hgt, y: x, w: hgt, h: w } : { x: y, y: 1 - x - w, w: hgt, h: w };
            rotate = (rotate + (clockwise ? 90 : 270)) % 360;
            draw();
        };

        const chips = PRESETS.map(([label, r]) => h('button', {
            class: 'lp-chip',
            type: 'button',
            'aria-pressed': String(r === ratio),
            onclick: (e) => {
                ratio = r;
                if (r !== null) rect = { ...FULL };
                chipBar.querySelectorAll('.lp-chip').forEach((chip) => chip.setAttribute('aria-pressed', String(chip === e.currentTarget)));
                fit();
                show();
            },
        }, label ?? t('lapis.editor.aspect_free')));
        const chipBar = h('div', { class: 'lp-chips', role: 'group', 'aria-label': t('lapis.editor.aspect_ratio') }, chips);

        const close = (result) => {
            backdrop.remove();
            document.removeEventListener('keydown', onKey, true);
            resolve(result);
            if (prev?.isConnected) prev.focus({ preventScroll: true });
        };
        const onKey = (e) => { if (e.key === 'Escape') { e.stopPropagation(); close(null); } };
        document.addEventListener('keydown', onKey, true);

        const apply = () => {
            const full = rect.x < 0.001 && rect.y < 0.001 && rect.w > 0.999 && rect.h > 0.999;
            close({ rotate, crop: full ? null : { x: round(rect.x), y: round(rect.y), w: round(rect.w), h: round(rect.h) } });
        };
        const reset = () => { rotate = 0; rect = { ...FULL }; draw(); };
        const titleId = 'lp-crop-title';

        const modal = h('div', { class: 'lp-modal', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId },
            h('header', { class: 'lp-panel-head' },
                h('h2', { id: titleId }, t('lapis.editor.crop_rotate_image')),
                h('button', { class: 'lp-btn lp-icon-btn', type: 'button', onclick: () => close(null), title: t('lapis.editor.close'), 'aria-label': t('lapis.editor.close') }, icon('x')),
            ),
            h('div', { class: 'lp-panel-body lp-crop' },
                h('div', { class: 'lp-crop-tools' },
                    h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm lp-flip-icon', type: 'button', onclick: () => turn(false) }, icon('rotate'), t('lapis.editor.rotate_left_90')),
                    h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => turn(true) }, icon('rotate'), t('lapis.editor.rotate_right_90')),
                    h('span', { class: 'lp-spacer' }),
                    place ? h('span', { class: 'lp-panel-meta' }, t('lapis.editor.aspect_ratio_fixed_place', { ratio: place.label })) : chipBar,
                ),
                stage,
                h('p', { class: 'lp-help' }, t('lapis.editor.crop_rotate_this_place_only')),
            ),
            h('footer', { class: 'lp-panel-foot' },
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: reset }, t('lapis.editor.reset_crop_rotation')),
                h('span', { class: 'lp-spacer' }),
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => close(null) }, t('lapis.editor.cancel')),
                h('button', { class: 'lp-btn lp-btn-primary', type: 'button', onclick: apply }, t('lapis.editor.apply')),
            ),
        );
        modal.addEventListener('keydown', trapFocus(modal));
        const backdrop = h('div', { class: 'lp-backdrop', onclick: (e) => { if (e.target === backdrop) close(null); } }, modal);

        img.addEventListener('load', draw);
        img.src = value.src;
        ui.append(backdrop);
        autofocus(modal, box);
    });
}
