// A toolbar panel: edit the note shown under the opening hours.

export default function (lapis) {
    const { h, t } = lapis;

    lapis.registerPanel('opening-hours', {
        label: t('opening_hours.title'),
        title: t('opening_hours.note_title'),
        render(body, panel) {
            const input = h('input', { class: 'lp-input', value: lapis.settings.get('hours_note') ?? '', 'aria-label': t('opening_hours.note') });

            body.append(
                h('div', { class: 'lp-field' }, h('span', { class: 'lp-label' }, t('opening_hours.note_label')), input),
                h('p', { class: 'lp-help' }, t('opening_hours.edit_on_page')),
            );

            panel.footer(
                h('span', { class: 'lp-spacer' }),
                h('button', {
                    class: 'lp-btn lp-btn-primary',
                    async onclick() {
                        try {
                            await lapis.settings.set('hours_note', input.value);
                            lapis.toast(t('opening_hours.note_saved'));
                            panel.close();
                        } catch (error) {
                            lapis.toast(error.message, 'error');
                        }
                    },
                }, t('lapis.editor.save')),
            );
        },
    });
}
