/**
 * Audit log panel (admins only).
 */

import { api, CHANGE_LABELS, h, state, t } from '../core.js';
import { panelShell, toast } from '../shell.js';

const LOG_ACTIONS = () => ({
    published: t('lapis.editor.published'), discarded: t('lapis.editor.discarded'), 'page.created': t('lapis.editor.page_created'), 'page.updated': t('lapis.editor.page_changed'), 'page.trashed': t('lapis.editor.page_trashed'), 'page.restored': t('lapis.editor.page_restored'), 'page.deleted': t('lapis.editor.page_deleted'),
    'settings.saved': t('lapis.editor.settings_saved'), 'media.uploaded': t('lapis.editor.file_uploaded'), 'media.replaced': t('lapis.editor.file_replaced'), 'media.deleted': t('lapis.editor.file_deleted'),
    'data.created': t('lapis.editor.record_created'), 'data.updated': t('lapis.editor.record_changed'), 'data.deleted': t('lapis.editor.record_deleted'), 'data.reordered': t('lapis.editor.records_reordered'),
    'form.created': t('lapis.editor.form_created'), 'form.updated': t('lapis.editor.form_updated'), 'form.deleted': t('lapis.editor.form_deleted'),
    'user.created': t('lapis.editor.user_created'), 'user.role': t('lapis.editor.role_changed'), 'user.disabled': t('lapis.editor.account_disabled'), 'user.enabled': t('lapis.editor.account_enabled'), 'user.deleted': t('lapis.editor.user_deleted'), 'user.password': t('lapis.editor.password_changed'), 'user.sessions_revoked': t('lapis.editor.sessions_revoked'), 'user.two_factor_enabled': t('lapis.editor.two_factor_enabled_log'), 'user.two_factor_disabled': t('lapis.editor.two_factor_disabled_log'), 'user.two_factor_reset': t('lapis.editor.two_factor_reset_log'), 'user.two_factor_recovery': t('lapis.editor.two_factor_codes_changed'),
    'auth.login': t('lapis.editor.signed_in'), 'auth.login_failed': t('lapis.editor.sign_in_failed'), 'auth.lockout': t('lapis.editor.sign_in_locked_out'),
    'auth.password_reset_requested': t('lapis.editor.password_reset_requested'), 'auth.password_reset': t('lapis.editor.password_reset'), 'auth.logout': t('lapis.editor.signed_out'),
    'gdpr.erased': t('lapis.editor.gdpr_erased'),
    signed_in: t('lapis.editor.signed_in'),
});

export function logPanel() {
    const body = h('div', { class: 'lp-log' });
    const meta = h('span', {}, '');
    const labels = LOG_ACTIONS();
    const action = h('select', { class: 'lp-select', 'aria-label': t('lapis.editor.what') },
        h('option', { value: 'changes', selected: true }, t('lapis.editor.changes')),
        h('option', { value: '' }, t('lapis.editor.everything')),
        ...[['published', t('lapis.editor.publishing')], ['page', t('lapis.editor.pages')], ['settings', t('lapis.editor.settings')], ['media', t('lapis.editor.media_library')], ['data', t('lapis.editor.data')], ['form', t('lapis.editor.forms')], ['user', t('lapis.editor.users')], ['gdpr', t('lapis.editor.gdpr')], ['auth', t('lapis.editor.sign_ins_security')]].map(([v, l]) => h('option', { value: v }, l)));
    const user = h('select', { class: 'lp-select', 'aria-label': t('lapis.editor.who') }, h('option', { value: '' }, t('lapis.editor.everyone')));
    const list = h('ul', { class: 'lp-log-list lp-list' });
    const more = h('button', { class: 'lp-btn lp-btn-secondary', hidden: true }, t('lapis.editor.earlier_entries'));
    const exportCsv = h('a', { class: 'lp-btn lp-btn-secondary' }, t('lapis.editor.export_csv'));
    const exportJson = h('a', { class: 'lp-btn lp-btn-secondary' }, t('lapis.editor.export_json'));
    let offset = 0;

    const exportUrl = (format) => {
        const params = new URLSearchParams({ format });
        if (action.value) params.set('action', action.value);
        if (user.value) params.set('user', user.value);
        return `${state.prefix}/api/log/export?${params}`;
    };

    const updateExports = () => {
        exportCsv.href = exportUrl('csv');
        exportJson.href = exportUrl('json');
    };

    const detail = (item) => {
        if (item.action === 'page.updated' && item.detail) {
            return Object.entries(item.detail).map(([key, change]) => (key === 'meta' ? t('lapis.editor.search_sharing') : key === 'title' ? `${t('lapis.editor.title')}: ${change.from} → ${change.to}` : key === 'path' ? `${t('lapis.editor.path')}: /${change.from} → /${change.to}` : key === 'status' ? (change.to === 'published' ? t('lapis.editor.made_public') : t('lapis.editor.hidden_lower')) : t(CHANGE_LABELS[key] ?? key))).join(', ');
        }
        if ((item.action === 'page.deleted' || item.action === 'page.trashed' || item.action === 'page.restored') && item.detail?.path) return item.detail.path;
        if (item.action === 'user.role' && item.detail?.detail) return ({ admin: t('lapis.common.admin'), editor: t('lapis.common.editor') })[item.detail.detail] ?? item.detail.detail;
        if (item.action.startsWith('auth.') && item.detail) {
            const parts = [];
            if (item.detail.scope === 'account') parts.push(t('lapis.editor.lockout_account'));
            else if (item.detail.scope === 'ip') parts.push(t('lapis.editor.lockout_ip'));
            if (item.detail.ip && item.detail.ip !== 'unknown') parts.push(t('lapis.editor.ip_address', { ip: item.detail.ip }));
            if (item.detail.user_agent) parts.push(item.detail.user_agent);
            return parts.join(' · ');
        }
        if (item.action === 'gdpr.erased' && item.detail?.deleted != null) return t('lapis.editor.count_submissions', { count: item.detail.deleted });
        if (item.detail?.blocks) return t('lapis.editor.count_changes', { count: item.detail.blocks });
        return '';
    };

    const load = async (append = false) => {
        const params = new URLSearchParams({ action: action.value, user: user.value, offset: String(offset) });
        const data = await api(`log?${params}`);
        meta.textContent = t('lapis.editor.count_entries', { count: data.total });
        const rows = data.items.map((item) => h('li', {},
            h('time', { datetime: item.at }, new Date(item.at.replace(' ', 'T') + 'Z').toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' })),
            h('div', {},
                h('strong', {}, labels[item.action] ?? item.action), ' ',
                item.url ? h('a', { href: item.url }, item.subject) : h('span', {}, item.subject),
                detail(item) ? h('small', { class: 'lp-help' }, detail(item)) : null,
            ),
            h('span', { class: 'lp-type' }, item.user === 'console' ? t('lapis.editor.command_line') : (item.user || '–')),
        ));
        if (!append) list.replaceChildren();
        list.append(...rows);
        if (!append && !rows.length) list.append(h('li', { class: 'lp-empty' }, t('lapis.editor.nothing_logged_yet')));
        offset += data.items.length;
        more.hidden = offset >= data.total;
    };

    const reload = () => { offset = 0; updateExports(); load().catch((e) => toast(e.message, 'error')); };
    action.addEventListener('change', reload);
    user.addEventListener('change', reload);
    more.addEventListener('click', () => load(true).catch((e) => toast(e.message, 'error')));

    api('users').then((data) => user.append(...data.items.map((u) => h('option', { value: String(u.id) }, u.name || u.email)))).catch(() => {});
    body.append(h('div', { class: 'lp-log-filters' }, action, user), list, more);
    reload();

    return panelShell(t('lapis.editor.log'), body, [exportCsv, exportJson], meta);
}
