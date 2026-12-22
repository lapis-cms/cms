/**
 * Pending drafts, editorial review requests & scheduled publishing panel.
 */

import { api, h, icon, isMultilingual, state, t } from '../core.js';
import { diffBadge, renderDiff } from '../diff.js';
import { panelShell, toast, updatePending } from '../shell.js';

export function changesPanel({ onDiscard, onPublish, onSubmitReview, onReviewsChanged } = {}) {
    const list = h('div', { class: 'lp-changes' });
    const canPublish = state.canPublish !== false;
    const requireApproval = Boolean(state.requireApproval);
    const typeLabel = { text: t('lapis.editor.text_lower'), richtext: t('lapis.editor.formatted_text'), image: t('lapis.editor.image'), link: t('lapis.editor.link_lower'), repeat: t('lapis.editor.list_order'), sections: t('lapis.editor.section_order') };
    const discardAllBtn = h('button', { class: 'lp-btn lp-btn-danger', disabled: state.pending === 0, onclick: () => onDiscard?.() }, icon('undo'), t('lapis.editor.discard_all'));
    const publishAllBtn = canPublish ? h('button', { class: 'lp-btn lp-btn-primary', disabled: state.pending === 0, onclick: () => onPublish?.() }, t('lapis.editor.publish_all')) : null;

    const renderBlockItems = (items, expandByDefault) => h('ul', { class: 'lp-change-list' }, ...items.map((item) => {
        const diffView = renderDiff(item.diff);
        const label = item.name.replace(/\.[a-z0-9_]+\./, ' › ');
        const meta = (typeLabel[item.type] ?? item.type) + ', ' + new Date(item.updated_at.replace(' ', 'T') + 'Z').toLocaleString(state.locale);

        if (!diffView) {
            return h('li', {},
                h('span', {}, label),
                h('small', {}, meta),
            );
        }

        return h('li', { class: 'lp-change-row' },
            h('details', { class: 'lp-change-item', open: expandByDefault },
                h('summary', {},
                    h('span', { class: 'lp-change-name' }, label),
                    diffBadge(item.diff),
                    h('small', {}, meta),
                ),
                h('div', { class: 'lp-change-diff' }, diffView),
            ),
        );
    }));

    const load = () => {
        list.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        const requests = requireApproval ? Promise.all([api('pending'), api('reviews')]) : api('pending').then((d) => [d, { items: [], rejected: [] }]);

        requests.then(([data, reviews]) => {
            const groups = new Map();
            for (const item of data.items) {
                if (!groups.has(item.scope)) groups.set(item.scope, { page: item.page, items: [] });
                groups.get(item.scope).items.push(item);
            }
            discardAllBtn.disabled = groups.size === 0;
            if (publishAllBtn) publishAllBtn.disabled = groups.size === 0;

            const pendingReviews = reviews?.items ?? [];
            const rejectedReviews = reviews?.rejected ?? [];
            const pendingByScope = new Map(pendingReviews.map((r) => [r.scope, r]));
            const rejectedByScope = new Map(rejectedReviews.map((r) => [r.scope, r]));

            if (requireApproval) {
                state.pendingReviews = pendingReviews.length;
                state.currentScopePendingReview = pendingByScope.has(state.page?.scope);
                onReviewsChanged?.();
            }

            const schedules = data.schedules ?? {};
            const when = (unix) => new Date(unix * 1000).toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' });
            const fmtDate = (iso) => new Date(iso.replace(' ', 'T') + 'Z').toLocaleString(state.locale);

            const scheduler = (scope) => {
                const box = h('div', { class: 'lp-schedule' });
                const render = () => {
                    const at = schedules[scope];
                    if (at) {
                        box.replaceChildren(
                            h('span', {}, t('lapis.editor.scheduled'), ' ', h('strong', {}, when(at))),
                            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: async () => {
                                try { await api('schedule', { scope, at: null }); delete schedules[scope]; render(); } catch (e) { toast(e.message, 'error'); }
                            } }, t('lapis.editor.cancel_schedule')),
                        );
                        return;
                    }
                    const input = h('input', { type: 'datetime-local', class: 'lp-input', 'aria-label': t('lapis.editor.publish_at') });
                    const tomorrow = new Date(Date.now() + 86400000);
                    tomorrow.setHours(8, 0, 0, 0);
                    input.value = new Date(tomorrow.getTime() - tomorrow.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
                    box.replaceChildren(
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => box.replaceChildren(
                            input,
                            h('button', { class: 'lp-btn lp-btn-primary lp-btn-sm', onclick: async () => {
                                const ms = new Date(input.value).getTime();
                                const at = Math.floor(ms / 1000);
                                if (!input.value || !Number.isFinite(at) || at <= Math.floor(Date.now() / 1000)) {
                                    toast(t('lapis.common.invalid_value'), 'error');
                                    input.focus();
                                    return;
                                }
                                try {
                                    await api('schedule', { scope, at });
                                    schedules[scope] = at;
                                    toast(t('lapis.editor.scheduled_time_drafts_saved_until', { time: when(at) }));
                                    render();
                                } catch (e) { toast(e.message, 'error'); }
                            } }, t('lapis.editor.schedule')),
                            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: render }, t('lapis.editor.cancel')),
                        ) }, t('lapis.editor.schedule_ellipsis')),
                    );
                };
                render();
                return box;
            };

            const sections = [];

            // Admin: pending review requests at the top of the Changes panel.
            if (canPublish && pendingReviews.length > 0) {
                sections.push(h('section', { class: 'lp-reviews-section' },
                    h('h3', { class: 'lp-reviews-heading' }, t('lapis.editor.pending_reviews'), ' ', h('span', { class: 'lp-count lp-count-inline' }, String(pendingReviews.length))),
                    ...pendingReviews.map((review) => {
                        const noteInput = h('input', {
                            type: 'text',
                            class: 'lp-input',
                            placeholder: t('lapis.editor.review_note_placeholder'),
                            'aria-label': t('lapis.editor.review_note_placeholder'),
                        });
                        const titleEl = review.page?.url
                            ? h('a', { href: review.page.url }, h('strong', {}, review.page.title))
                            : h('strong', {}, review.page?.title ?? review.scope);
                        const scopeItems = groups.get(review.scope)?.items ?? [];

                        const approveBtn = h('button', {
                            class: 'lp-btn lp-btn-primary lp-btn-sm',
                            type: 'button',
                            onclick: async () => {
                                approveBtn.disabled = true;
                                rejectBtn.disabled = true;
                                try {
                                    const result = await api(`reviews/${review.id}/approve`, { note: noteInput.value });
                                    updatePending(result.pending);
                                    document.querySelectorAll('[data-lapis-draft]').forEach((el) => {
                                        if (el.dataset.lapisScope === review.scope) el.removeAttribute('data-lapis-draft');
                                    });
                                    toast(t('lapis.editor.review_approved'));
                                    load();
                                } catch (e) {
                                    toast(e.message, 'error');
                                    approveBtn.disabled = false;
                                    rejectBtn.disabled = false;
                                }
                            },
                        }, t('lapis.editor.approve_and_publish'));

                        const rejectBtn = h('button', {
                            class: 'lp-btn lp-btn-secondary lp-btn-sm',
                            type: 'button',
                            onclick: async () => {
                                approveBtn.disabled = true;
                                rejectBtn.disabled = true;
                                try {
                                    await api(`reviews/${review.id}/reject`, { note: noteInput.value });
                                    toast(t('lapis.editor.review_rejected'));
                                    load();
                                } catch (e) {
                                    toast(e.message, 'error');
                                    approveBtn.disabled = false;
                                    rejectBtn.disabled = false;
                                }
                            },
                        }, t('lapis.editor.request_changes'));

                        return h('article', { class: 'lp-review-card' },
                            h('header', { class: 'lp-review-card-head' },
                                titleEl,
                                h('small', { class: 'lp-type' }, t('lapis.editor.submitted_by_author', { author: review.author_name }), ' · ', fmtDate(review.created_at)),
                            ),
                            review.submitted_note ? h('p', { class: 'lp-review-note' }, review.submitted_note) : null,
                            scopeItems.length ? renderBlockItems(scopeItems, scopeItems.length <= 4) : null,
                            h('div', { class: 'lp-review-actions' }, noteInput, rejectBtn, approveBtn),
                        );
                    }),
                ));
            }

            // Editor: show feedback banners for any rejected review requests not attached to a draft group below.
            if (!canPublish && rejectedReviews.length > 0) {
                for (const rev of rejectedReviews) {
                    if (groups.has(rev.scope)) continue;
                    const label = rev.page?.title ?? rev.scope;
                    sections.push(h('div', { class: 'lp-review-feedback' },
                        h('strong', {}, t('lapis.editor.changes_requested'), ': ', label),
                        rev.review_note ? h('p', {}, rev.review_note) : null,
                    ));
                }
            }

            const multi = isMultilingual();
            const groupLocale = (scope, group) => {
                if (scope === 'global') return group.page?.locale ?? state.defaultLocale;
                if (scope.startsWith('global:')) return scope.slice(7);
                return group.page?.locale ?? null;
            };

            const entries = [...groups];
            if (multi) {
                entries.sort(([scopeA, groupA], [scopeB, groupB]) => {
                    const aActive = groupLocale(scopeA, groupA) === state.locale ? 0 : 1;
                    const bActive = groupLocale(scopeB, groupB) === state.locale ? 0 : 1;
                    return aActive - bActive;
                });
            }

            const expandByDefault = data.items.length <= 6;

            if (entries.length) {
                for (const [scope, group] of entries) {
                    const loc = multi ? groupLocale(scope, group) : null;
                    const heading = group.page?.url
                        ? h('a', { href: group.page.url }, h('strong', {}, group.page.title))
                        : h('strong', {}, group.page?.title ?? scope);
                    const headerTitle = loc
                        ? h('span', { class: 'lp-change-title' }, heading, h('span', { class: 'lp-locale-tag' }, loc.toUpperCase()))
                        : heading;
                    const pendingRev = pendingByScope.get(scope);
                    const rejectedRev = rejectedByScope.get(scope);
                    const pageId = scope.startsWith('page:') ? Number(scope.slice(5)) : null;

                    const primaryAction = canPublish
                        ? h('button', { class: 'lp-btn lp-btn-primary lp-btn-sm', onclick: () => onPublish?.([scope]) }, t('lapis.editor.publish'))
                        : h('button', {
                            class: 'lp-btn lp-btn-primary lp-btn-sm',
                            onclick: async () => {
                                const ok = await onSubmitReview?.(scope, pageId, '');
                                if (ok) load();
                            },
                        }, t('lapis.editor.submit_for_review'));

                    sections.push(h('section', { class: 'lp-change-group' },
                        h('header', {},
                            headerTitle,
                            pendingRev ? h('span', { class: 'lp-badge lp-badge-review' }, t('lapis.editor.pending_review')) : null,
                            h('span', { class: 'lp-type' }, t('lapis.editor.count_changes', { count: group.items.length })),
                            h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => onDiscard?.([scope]) }, t('lapis.editor.discard')),
                            primaryAction,
                        ),
                        !canPublish && rejectedRev ? h('div', { class: 'lp-review-feedback' },
                            h('strong', {}, t('lapis.editor.changes_requested'), rejectedRev.review_note ? ': ' : ''),
                            rejectedRev.review_note ? h('span', {}, rejectedRev.review_note) : null,
                        ) : null,
                        canPublish && (scope.startsWith('page:') || scope === 'global' || scope.startsWith('global:')) ? scheduler(scope) : null,
                        renderBlockItems(group.items, expandByDefault),
                    ));
                }
            } else if (sections.length === 0) {
                sections.push(h('p', { class: 'lp-empty' }, t('lapis.editor.no_drafts_everything_published')));
            }

            list.replaceChildren(...sections);
        }).catch((e) => {
            toast(e.message, 'error');
            list.replaceChildren(
                h('p', { class: 'lp-empty' }, e.message, ' ', h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: load }, t('lapis.editor.retry_now'))),
            );
        });
    };
    load();

    return panelShell(t('lapis.editor.drafts'), [
        h('p', { class: 'lp-help' }, t('lapis.editor.only_signed_in_editors_see')),
        list,
    ], [
        discardAllBtn,
        h('span', { class: 'lp-spacer' }),
        publishAllBtn,
    ], t('lapis.editor.count_waiting_published', { count: state.pending }));
}
