/**
 * The signed-in user's account: two-factor sign-in (an authenticator app's TOTP code, and recovery codes).
 */

import { api, field, h, state, t } from '../core.js';
import { panelShell, toast } from '../shell.js';

const codeInput = () => h('input', { class: 'lp-input lp-code-input', type: 'text', inputmode: 'numeric', autocomplete: 'one-time-code', maxlength: 12, placeholder: '123 456', spellcheck: false });

export function accountPanel() {
    const body = h('div', { class: 'lp-account' });
    const show = (...nodes) => body.replaceChildren(...nodes);

    const copy = async (text, fallback) => {
        try { await navigator.clipboard.writeText(text); toast(t('lapis.editor.copied')); } catch { fallback?.select(); }
    };

    const download = (codes) => {
        const header = t('lapis.editor.two_factor_file_header', { email: state.user?.email ?? '', site: location.host });
        const url = URL.createObjectURL(new Blob([`${header}\n\n${codes.join('\n')}\n`], { type: 'text/plain' }));
        const link = h('a', { href: url, download: 'lapis-recovery-codes.txt' });
        document.body.append(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    };

    // Step 3: the recovery codes, shown once, until the user says they saved them.
    const recoveryCodes = (codes, heading) => {
        const saved = h('input', { type: 'checkbox', id: 'lp-2fa-saved' });
        const done = h('button', { class: 'lp-btn lp-btn-primary', type: 'button', disabled: true, onclick: load }, t('lapis.editor.done'));
        saved.addEventListener('change', () => { done.disabled = !saved.checked; });
        show(
            h('h3', { class: 'lp-account-step' }, heading),
            h('p', { class: 'lp-help' }, t('lapis.editor.two_factor_codes_help')),
            h('ul', { class: 'lp-recovery-codes' }, ...codes.map((code) => h('li', {}, code))),
            h('div', { class: 'lp-account-actions' },
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => copy(codes.join('\n')) }, t('lapis.editor.copy')),
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => download(codes) }, t('lapis.editor.two_factor_download')),
            ),
            h('label', { class: 'lp-check', for: 'lp-2fa-saved' }, saved, t('lapis.editor.two_factor_saved')),
            h('div', { class: 'lp-account-actions' }, done),
        );
    };

    // Steps 1 and 2: scan, then prove the app shows the right code.
    const setup = async () => {
        let data;
        try { data = await api('2fa/setup', {}); } catch (e) { toast(e.message, 'error'); return; }
        const key = h('input', { class: 'lp-input lp-mono', value: data.secret.match(/.{1,4}/g).join(' '), readonly: true });
        const code = codeInput();
        const error = h('p', { class: 'lp-field-error', role: 'alert', hidden: true });
        const form = h('form', { class: 'lp-account-form', onsubmit: async (e) => {
            e.preventDefault();
            try {
                const result = await api('2fa/confirm', { code: code.value });
                toast(t('lapis.editor.two_factor_enabled'));
                recoveryCodes(result.recovery_codes, t('lapis.editor.two_factor_step_codes'));
            } catch (err) {
                error.hidden = false;
                error.textContent = err.message;
                code.select();
            }
        } },
            field(t('lapis.editor.two_factor_code_label'), code),
            error,
            h('div', { class: 'lp-account-actions' },
                h('button', { class: 'lp-btn lp-btn-primary', type: 'submit' }, t('lapis.editor.two_factor_turn_on')),
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: load }, t('lapis.editor.cancel')),
            ),
        );
        show(
            h('h3', { class: 'lp-account-step' }, t('lapis.editor.two_factor_step_scan')),
            h('p', { class: 'lp-help' }, t('lapis.editor.two_factor_scan_help')),
            h('div', { class: 'lp-qr', html: data.svg }), // made by the server (Lapis\Support\QrCode): no network, no library
            h('details', { class: 'lp-account-key' },
                h('summary', {}, t('lapis.editor.two_factor_cant_scan')),
                field(t('lapis.editor.two_factor_key'), key),
                h('button', { class: 'lp-btn lp-btn-secondary lp-btn-sm', type: 'button', onclick: () => copy(data.secret, key) }, t('lapis.editor.copy')),
            ),
            h('h3', { class: 'lp-account-step' }, t('lapis.editor.two_factor_step_confirm')),
            form,
        );
        code.focus();
    };

    // Turning it off and new recovery codes ask for the password, or a current authenticator code.
    const confirmIdentity = ({ path, label, help, danger = false, done }) => {
        let byCode = false;
        const password = h('input', { class: 'lp-input', type: 'password', autocomplete: 'current-password' });
        const code = codeInput();
        const holder = h('div', {}, field(t('lapis.common.password'), password));
        const error = h('p', { class: 'lp-field-error', role: 'alert', hidden: true });
        const toggle = h('button', { class: 'lp-account-link', type: 'button', onclick: () => {
            byCode = !byCode;
            holder.replaceChildren(byCode ? field(t('lapis.editor.two_factor_code_label'), code) : field(t('lapis.common.password'), password));
            toggle.textContent = byCode ? t('lapis.editor.two_factor_use_password') : t('lapis.editor.two_factor_use_code');
            (byCode ? code : password).focus();
        } }, t('lapis.editor.two_factor_use_code'));
        show(
            h('h3', { class: 'lp-account-step' }, label),
            h('p', { class: 'lp-help' }, [help, t('lapis.editor.two_factor_confirm_intro')].filter(Boolean).join(' ')),
            h('form', { class: 'lp-account-form', onsubmit: async (e) => {
                e.preventDefault();
                try { done(await api(path, byCode ? { code: code.value } : { password: password.value })); } catch (err) {
                    error.hidden = false;
                    error.textContent = err.message;
                }
            } },
                holder, toggle, error,
                h('div', { class: 'lp-account-actions' },
                    h('button', { class: 'lp-btn ' + (danger ? 'lp-btn-danger' : 'lp-btn-primary'), type: 'submit' }, label),
                    h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: load }, t('lapis.editor.cancel')),
                ),
            ),
        );
        password.focus();
    };

    const overview = (status) => {
        const heading = h('h3', { class: 'lp-account-step' }, t('lapis.editor.two_factor'));

        if (!status.enabled) {
            show(heading, h('p', { class: 'lp-callout' }, t('lapis.editor.two_factor_is_off')), h('p', { class: 'lp-help' }, t('lapis.editor.two_factor_intro')),
                h('div', { class: 'lp-account-actions' }, h('button', { class: 'lp-btn lp-btn-primary', type: 'button', onclick: setup }, t('lapis.editor.two_factor_set_up'))));
            return;
        }

        show(
            heading,
            h('p', { class: 'lp-callout' }, t('lapis.editor.two_factor_is_on'), ' ', t('lapis.editor.two_factor_codes_left', { count: status.recovery_remaining })),
            h('div', { class: 'lp-account-actions' },
                h('button', { class: 'lp-btn lp-btn-secondary', type: 'button', onclick: () => confirmIdentity({
                    path: '2fa/recovery', label: t('lapis.editor.two_factor_new_codes'), help: t('lapis.editor.two_factor_new_codes_help'),
                    done: (result) => recoveryCodes(result.recovery_codes, t('lapis.editor.two_factor_new_codes')),
                }) }, t('lapis.editor.two_factor_new_codes')),
                h('button', { class: 'lp-btn lp-btn-danger', type: 'button', onclick: () => confirmIdentity({
                    path: '2fa/disable', label: t('lapis.editor.two_factor_turn_off'), danger: true,
                    done: () => { toast(t('lapis.editor.two_factor_disabled')); load(); },
                }) }, t('lapis.editor.two_factor_turn_off')),
            ),
        );
    };

    function load() {
        api('2fa').then(overview).catch((e) => toast(e.message, 'error'));
    }

    body.append(h('p', { class: 'lp-empty' }, t('lapis.editor.loading')));
    load();

    return panelShell(t('lapis.editor.account'), body);
}
