/**
 * Pending drafts & scheduled publishing panel.
 */

import { api, h, icon, isMultilingual, state, t } from '../core.js';
import { diffBadge, renderDiff } from '../diff.js';
import { panelShell, toast } from '../shell.js';

export function changesPanel({ onDiscard, onPublish } = {}) {
    const list = h('div', { class: 'lp-changes' });
    const typeLabel = { text: t('lapis.editor.text_lower'), richtext: t('lapis.editor.formatted_text'), image: t('lapis.editor.image'), link: t('lapis.editor.link_lower'), repeat: t('lapis.editor.list_order'), sections: t('lapis.editor.section_order') };
    const discardAllBtn = h('button', { class: 'lp-btn lp-btn-danger', disabled: state.pending === 0, onclick: () => onDiscard?.() }, icon('undo'), t('lapis.editor.discard_all'));
    const publishAllBtn = h('button', { class: 'lp-btn lp-btn-primary', disabled: state.pending === 0, onclick: () => onPublish?.() }, t('lapis.editor.publish_all'));

    const load = () => {
        list.replaceChildren(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
        api('pending').then((data) => {
            const groups = new Map();
            for (const item of data.items) {
                if (!groups.has(item.scope)) groups.set(item.scope, { page: item.page, items: [] });
                groups.get(item.scope).items.push(item);
            }
            discardAllBtn.disabled = groups.size === 0;
            publishAllBtn.disabled = groups.size === 0;

            const schedules = data.schedules ?? {};
            const when = (unix) => new Date(unix * 1000).toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' });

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

            list.replaceChildren(...(entries.length ? entries.map(([scope, group]) => {
                const loc = multi ? groupLocale(scope, group) : null;
                const heading = group.page?.url
                    ? h('a', { href: group.page.url }, h('strong', {}, group.page.title))
                    : h('strong', {}, group.page?.title ?? scope);
                const headerTitle = loc
                    ? h('span', { class: 'lp-change-title' }, heading, h('span', { class: 'lp-locale-tag' }, loc.toUpperCase()))
                    : heading;

                return h('section', { class: 'lp-change-group' },
                    h('header', {},
                        headerTitle,
                        h('span', { class: 'lp-type' }, t('lapis.editor.count_changes', { count: group.items.length })),
                        h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => onDiscard?.([scope]) }, t('lapis.editor.discard')),
                        h('button', { class: 'lp-btn lp-btn-primary lp-btn-sm', onclick: () => onPublish?.([scope]) }, t('lapis.editor.publish')),
                    ),
                    scope.startsWith('page:') || scope === 'global' || scope.startsWith('global:') ? scheduler(scope) : null,
                    h('ul', { class: 'lp-change-list' }, ...group.items.map((item) => {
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
                    })),
                );
            }) : [h('p', { class: 'lp-empty' }, t('lapis.editor.no_drafts_everything_published'))]));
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
