// Editor for the `hours` block type: one row per line, "Days: 08:00-16:00" or "Days: closed".

export default function (lapis) {
    const { h, t } = lapis;
    const closed = () => t('opening_hours.closed');

    const toText = (rows) => (rows ?? []).map((r) => `${r.days}: ${r.closed ? closed() : `${r.open}-${r.close}`}`).join('\n');

    const toRows = (text) => text.split('\n').map((line) => line.trim()).filter(Boolean).map((line) => {
        const [days, hours = ''] = line.split(/:\s(?=.*$)/);
        if (hours.trim().toLowerCase() === closed().toLowerCase() || /^closed$/i.test(hours.trim())) return { days, closed: true };
        const [open, close] = hours.split(/\s*[-–]\s*/);
        return { days, open, close };
    });

    lapis.registerBlockType('hours', {
        title: t('opening_hours.click_to_edit'),
        edit(el, value) {
            return new Promise((resolve) => {
                const textarea = h('textarea', { rows: 7, style: 'width:100%;font:inherit;padding:8px', 'aria-label': t('opening_hours.title') }, toText(value));
                const close = (result) => { dialog.close(); dialog.remove(); resolve(result); };
                const dialog = h('dialog', { class: 'lapis-hours-dialog', style: 'max-width:420px;width:92vw;border:0;border-radius:12px;padding:20px;font:15px/1.45 system-ui' },
                    h('h2', { style: 'margin:0 0 4px;font-size:18px' }, t('opening_hours.title')),
                    h('p', { style: 'margin:0 0 12px;color:#555' }, t('opening_hours.one_per_line', { closed: closed() })),
                    textarea,
                    h('div', { style: 'display:flex;gap:8px;justify-content:flex-end;margin-top:12px' },
                        h('button', { type: 'button', onclick: () => close(null) }, t('lapis.editor.cancel')),
                        h('button', { type: 'button', onclick: () => close(toRows(textarea.value)) }, t('lapis.editor.save')),
                    ),
                );
                dialog.addEventListener('cancel', () => resolve(null));
                document.body.append(dialog);
                dialog.showModal();
                textarea.focus();
            });
        },
    });
}
