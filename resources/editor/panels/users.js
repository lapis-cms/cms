/**
 * Users and roles management panel (admins only).
 */

import { api, field, h, icon, state, t } from '../core.js';
import { panelShell, toast } from '../shell.js';

export function usersPanel() {
    const body = h('div', { class: 'lp-users' });
    const foot = h('footer', { class: 'lp-panel-foot' });
    const meta = h('span', {}, '');
    let data = { items: [], roles: {}, me: null, mail: false };

    const roleSelect = (value, onchange) => h('select', { class: 'lp-select lp-select-sm', 'aria-label': t('lapis.editor.role'), onchange }, ...Object.entries(data.roles).map(([key, label]) => h('option', { value: key, selected: key === value }, label)));

    const save = async (path, payload, done) => {
        try {
            const result = await api(path, payload);
            data.items = result.items ?? data.items;
            toast(done);
            list();
        } catch (e) { toast(e.message, 'error'); list(); }
    };

    const list = () => {
        meta.textContent = t('lapis.editor.count_users', { count: data.items.length });
        body.replaceChildren(h('ul', { class: 'lp-records lp-list' }, ...data.items.map((user) => {
            const me = user.id === data.me;
            return h('li', { class: 'lp-user' + (user.disabled ? ' lp-user-disabled' : '') },
                h('div', { class: 'lp-user-who' },
                    h('strong', {}, user.name || user.email),
                    h('span', { class: 'lp-type' }, [user.name ? user.email : null, user.disabled ? t('lapis.editor.disabled') : null, user.two_factor ? t('lapis.editor.two_factor_badge') : null, me ? t('lapis.editor.you') : null].filter(Boolean).join(' · ')),
                    h('small', { class: 'lp-help' }, t('lapis.editor.last_sign_in_time', { time: user.last_login_at ? new Date(user.last_login_at.replace(' ', 'T') + 'Z').toLocaleString(state.locale, { dateStyle: 'medium', timeStyle: 'short' }) : '–' })),
                ),
                me ? h('span', { class: 'lp-tag' }, data.roles[user.role] ?? user.role) : roleSelect(user.role, (e) => save('users/update', { id: user.id, role: e.target.value }, t('lapis.editor.role_saved'))),
                me ? null : h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => save('users/update', { id: user.id, disabled: !user.disabled }, user.disabled ? t('lapis.editor.account_enabled_sentence') : t('lapis.editor.account_disabled_sentence')) }, user.disabled ? t('lapis.editor.enable') : t('lapis.editor.disable')),
                me || !user.two_factor ? null : h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => { if (confirm(t('lapis.editor.two_factor_reset_confirm', { email: user.email }))) save('users/two-factor-reset', { id: user.id }, t('lapis.editor.two_factor_reset_done')); } }, t('lapis.editor.two_factor_reset')),
                me ? null : h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', onclick: () => { if (confirm(t('lapis.editor.sign_out_everywhere_confirm', { email: user.email }))) save('users/sign-out', { id: user.id }, t('lapis.editor.signed_out_everywhere_sentence')); } }, t('lapis.editor.sign_out_everywhere')),
                me ? null : h('button', { class: 'lp-btn lp-icon-btn', title: t('lapis.editor.delete'), onclick: () => { if (confirm(t('lapis.editor.delete_account_email_cannot_undone', { email: user.email }))) save('users/delete', { id: user.id }, t('lapis.editor.deleted')); } }, icon('trash')),
            );
        })), h('p', { class: 'lp-help lp-list-note' }, t('lapis.editor.admins_can_everything_editors_work')));
        foot.replaceChildren(h('span', { class: 'lp-spacer' }), h('button', { class: 'lp-btn lp-btn-primary', onclick: create }, icon('plus'), t('lapis.editor.new_user')));
    };

    const create = () => {
        const email = h('input', { class: 'lp-input', type: 'email', autocomplete: 'off' });
        const name = h('input', { class: 'lp-input' });
        const role = roleSelect('editor', null);
        const errors = h('p', { class: 'lp-field-error', hidden: true });
        body.replaceChildren(
            h('button', { class: 'lp-btn lp-btn-secondary lp-back', onclick: list }, t('lapis.editor.back_list')),
            field(t('lapis.common.e_mail_address'), email), field(t('lapis.editor.name'), name), field(t('lapis.editor.role'), role), errors,
            h('p', { class: 'lp-help' }, data.mail ? t('lapis.editor.new_user_gets_e_mail') : t('lapis.editor.get_password_pass_on_user')),
        );
        foot.replaceChildren(h('span', { class: 'lp-spacer' }), h('button', { class: 'lp-btn lp-btn-primary', onclick: async () => {
            try {
                const result = await api('users', { email: email.value, name: name.value, role: role.value });
                const password = h('input', { class: 'lp-input', value: result.password, readonly: true });
                body.replaceChildren(
                    h('div', { class: 'lp-callout' }, result.invited ? t('lapis.editor.invitation_sent_email', { email: email.value }) : t('lapis.editor.account_created_email', { email: email.value })),
                    field(t('lapis.common.password'), password, t('lapis.editor.shown_only_now_pass_on')),
                );
                foot.replaceChildren(
                    h('button', { class: 'lp-btn lp-btn-secondary', onclick: async () => { try { await navigator.clipboard.writeText(result.password); toast(t('lapis.editor.copied')); } catch { password.select(); } } }, t('lapis.editor.copy')),
                    h('span', { class: 'lp-spacer' }),
                    h('button', { class: 'lp-btn lp-btn-primary', onclick: load }, t('lapis.editor.done')),
                );
            } catch (e) {
                errors.hidden = false;
                errors.textContent = Object.values(e.data?.errors ?? {})[0] ?? e.message;
            }
        } }, t('lapis.editor.create')));
        email.focus();
    };

    const load = () => api('users').then((result) => { data = result; list(); }).catch((e) => toast(e.message, 'error'));
    body.append(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    load();

    const panel = panelShell(t('lapis.editor.users'), body, null, meta);
    panel.append(foot);
    return panel;
}
