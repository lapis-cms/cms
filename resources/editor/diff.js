/**
 * Accessible visual diff renderer shared by the Drafts (Changes) and History panels.
 * Every text segment is rendered via text nodes (never innerHTML).
 */

import { h, isSafeHref, t } from './core.js';

const STATUS_META = {
    added: { symbol: '+', key: 'lapis.editor.diff_added', cls: 'lp-diff-added' },
    modified: { symbol: '~', key: 'lapis.editor.diff_modified', cls: 'lp-diff-modified' },
    removed: { symbol: '−', key: 'lapis.editor.diff_removed', cls: 'lp-diff-removed' },
    unchanged: { symbol: '', key: 'lapis.editor.diff_unchanged', cls: 'lp-diff-unchanged' },
};

const FIELD_LABELS = {
    src: 'lapis.editor.diff_field_src',
    alt: 'lapis.editor.diff_field_alt',
    focus: 'lapis.editor.diff_field_focus',
    label: 'lapis.editor.diff_field_label',
    href: 'lapis.editor.diff_field_href',
    newTab: 'lapis.editor.diff_field_new_tab',
};

export function diffBadge(diff) {
    const meta = STATUS_META[diff?.status] ?? STATUS_META.modified;

    return h('span', { class: `lp-diff-badge ${meta.cls}` },
        meta.symbol ? h('span', { class: 'lp-diff-sym', 'aria-hidden': 'true' }, meta.symbol) : null,
        t(meta.key),
    );
}

function renderSegments(segments) {
    return h('div', { class: 'lp-diff-text' },
        ...segments.map((seg) => {
            if (seg.op === 'added') return h('ins', { class: 'lp-diff-ins' }, seg.text);
            if (seg.op === 'removed') return h('del', { class: 'lp-diff-del' }, seg.text);
            return document.createTextNode(seg.text);
        }),
    );
}

function formatFieldValue(field, value) {
    if (field === 'newTab') return value === 'true' ? t('lapis.common.yes') : t('lapis.common.no');
    return value;
}

function renderFieldList(fields, moreFields = 0) {
    if (!fields?.length) {
        return h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_unchanged'));
    }

    const list = h('dl', { class: 'lp-diff-fields' });

    for (const entry of fields) {
        const label = FIELD_LABELS[entry.field] ? t(FIELD_LABELS[entry.field]) : entry.field;
        const dd = h('dd', {});

        if (entry.segments?.length) {
            dd.append(renderSegments(entry.segments));
        } else {
            const oldVal = formatFieldValue(entry.field, entry.old ?? '');
            const newVal = formatFieldValue(entry.field, entry.new ?? '');

            if (oldVal) dd.append(h('del', { class: 'lp-diff-del' }, oldVal));
            if (oldVal && newVal) dd.append(h('span', { class: 'lp-diff-arrow', 'aria-hidden': 'true' }, ' → '));
            if (newVal) dd.append(h('ins', { class: 'lp-diff-ins' }, newVal));
            if (!oldVal && !newVal) dd.append(h('em', { class: 'lp-diff-empty' }, t('lapis.editor.empty')));
        }

        list.append(h('dt', {}, label), dd);
    }

    if (moreFields > 0) {
        return h('div', { class: 'lp-diff-block' },
            list,
            h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_more_fields', { count: moreFields })),
        );
    }

    return list;
}

function renderImageThumb(img, variant) {
    const src = img?.src ?? '';
    const sign = variant === 'old' ? '−' : '+';
    const cls = variant === 'old' ? 'lp-diff-thumb lp-diff-thumb-del' : 'lp-diff-thumb lp-diff-thumb-ins';

    return h('figure', { class: cls },
        h('span', { class: 'lp-diff-thumb-sign', 'aria-hidden': 'true' }, sign),
        src && isSafeHref(src)
            ? h('img', { src, alt: img?.alt ?? '' })
            : h('em', { class: 'lp-diff-empty' }, t('lapis.editor.no_image_placeholder')),
    );
}

function renderImageDiff(diff) {
    const parts = [];

    if ((diff.old?.src ?? '') !== (diff.new?.src ?? '')) {
        parts.push(h('div', { class: 'lp-diff-images' },
            renderImageThumb(diff.old, 'old'),
            h('span', { class: 'lp-diff-arrow', 'aria-hidden': 'true' }, '→'),
            renderImageThumb(diff.new, 'new'),
        ));
    }

    if (diff.fields?.length) {
        parts.push(renderFieldList(diff.fields));
    }

    return h('div', { class: 'lp-diff-block' }, ...parts);
}

function renderListSummary(diff) {
    const pills = [];

    if (diff.added > 0) pills.push(h('ins', { class: 'lp-diff-ins lp-diff-pill' }, t('lapis.editor.diff_items_added', { count: diff.added })));
    if (diff.removed > 0) pills.push(h('del', { class: 'lp-diff-del lp-diff-pill' }, t('lapis.editor.diff_items_removed', { count: diff.removed })));
    if (diff.changed > 0) pills.push(h('span', { class: 'lp-diff-pill lp-diff-pill-mod' }, t('lapis.editor.diff_items_changed', { count: diff.changed })));
    if (diff.reordered) pills.push(h('span', { class: 'lp-diff-pill lp-diff-pill-mod' }, t('lapis.editor.diff_items_reordered')));

    if (!pills.length) {
        return h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_unchanged'));
    }

    return h('div', { class: 'lp-diff-pills' }, ...pills);
}

export function renderDiff(diff) {
    if (!diff) return null;

    if (diff.status === 'unchanged') {
        return h('div', { class: 'lp-diff' }, h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_unchanged')));
    }

    if (diff.kind === 'text') {
        const body = diff.segments?.length
            ? renderSegments(diff.segments)
            : h('em', { class: 'lp-diff-empty' }, t('lapis.editor.empty'));

        return h('div', { class: 'lp-diff' },
            diff.formatting_only ? h('p', { class: 'lp-diff-note' }, t('lapis.editor.diff_formatting_changed')) : null,
            body,
        );
    }

    if (diff.kind === 'image') {
        return h('div', { class: 'lp-diff' }, renderImageDiff(diff));
    }

    if (diff.kind === 'link') {
        return h('div', { class: 'lp-diff' }, renderFieldList(diff.fields));
    }

    if (diff.kind === 'repeat') {
        return h('div', { class: 'lp-diff' }, renderListSummary(diff));
    }

    if (diff.kind === 'json') {
        return h('div', { class: 'lp-diff' },
            Array.isArray(diff.fields) ? renderFieldList(diff.fields, diff.more_fields ?? 0) : renderListSummary(diff),
        );
    }

    return null;
}
