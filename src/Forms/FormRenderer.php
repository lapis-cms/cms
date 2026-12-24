<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Forms\Fields\File;
use Lapis\Http\CspNonce;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Support\Html;
use Lapis\View\Cms;
use Lapis\View\EditorInjector;
use Tempest\Container\Singleton;

use function array_any;
use function array_filter;
use function array_intersect;
use function array_key_exists;
use function array_keys;
use function count;
use function implode;
use function in_array;
use function is_scalar;
use function json_encode;
use function min;
use function preg_replace;
use function strtoupper;
use function Tempest\Intl\translate;
use function trim;

use const ARRAY_FILTER_USE_BOTH;

/**
 * HTML of a form. Labels, help texts, the button and the success message are
 * editable blocks (global scope: the same form reads the same everywhere).
 * Works without JavaScript; with htmx on the page it submits in place.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods one form's HTML with its editable texts; the inputs themselves are in FormControls.
#[Singleton]
final readonly class FormRenderer
{
    /**
     * Progressive enhancement of showWhen and steps: hides (and disables) what does not apply, one step at a time with Back and Next.
     * Inside the form, so htmx runs it again after a swap. The listeners are added once and call the newest run's functions.
     */
    private const string SCRIPT = <<<'JS'
    (() => {
      const f = document.currentScript.closest('form');
      const inputs = (root) => [...root.querySelectorAll('input,select,textarea')].filter((e) => e.name && !e.name.startsWith('_'));
      const value = (name) => inputs(f).filter((e) => e.name === name && !e.disabled && (!['checkbox', 'radio'].includes(e.type) || e.checked)).map((e) => e.value).pop() ?? '';
      const matches = (when) => Object.entries(when).every(([name, x]) => (typeof x === 'boolean' ? (value(name) !== '') === x : [].concat(x).map(String).includes(value(name))));
      const steps = [...f.querySelectorAll('[data-lapis-step]')];
      const items = [...f.querySelectorAll('.lapis-form-steps > li')];
      const status = f.querySelector('[data-lapis-step-of]');
      let current = Math.max(0, steps.findIndex((s) => s.hasAttribute('data-lapis-step-active')));
      const open = () => steps.filter((s) => !s.hasAttribute('data-lapis-skip'));
      const at = () => open().indexOf(steps[current]);
      const refresh = () => {
        inputs(f).forEach((e) => (e.disabled = false));
        for (const part of f.querySelectorAll('[data-lapis-show-when]')) {
          const shown = matches(JSON.parse(part.dataset.lapisShowWhen));
          if (part.hasAttribute('data-lapis-step')) part.toggleAttribute('data-lapis-skip', !shown);
          else part.hidden = !shown;
          if (!shown) inputs(part).forEach((e) => (e.disabled = true));
        }
        if (!steps.length) return;
        const visible = open();
        if (at() < 0) current = Math.max(0, steps.indexOf(visible.find((s) => steps.indexOf(s) > current) ?? visible.at(-1)));
        steps.forEach((s, i) => {
          s.hidden = i !== current;
          items[i].hidden = s.hasAttribute('data-lapis-skip');
          items[i].firstElementChild.textContent = visible.indexOf(s) + 1;
          if (i === current) items[i].setAttribute('aria-current', 'step');
          else items[i].removeAttribute('aria-current');
        });
        const last = at() >= visible.length - 1;
        f.querySelector('[data-lapis-back]').hidden = at() <= 0;
        f.querySelector('[data-lapis-next]').hidden = last;
        f.querySelectorAll('[data-lapis-final]').forEach((e) => (e.hidden = !last));
        status.hidden = false;
        status.textContent = status.dataset.lapisStepOf.replace('{current}', at() + 1).replace('{total}', visible.length);
      };
      const go = (by) => {
        const step = open()[at() + by];
        if (!step) return;
        current = steps.indexOf(step);
        refresh();
        inputs(step).find((e) => !e.disabled)?.focus();
      };
      const next = () => inputs(steps[current]).every((e) => e.disabled || e.reportValidity()) && go(1);
      if (!f.lapisForm) {
        f.addEventListener('input', () => f.lapisForm.refresh());
        f.addEventListener('click', (e) => {
          if (e.target.closest('[data-lapis-back]')) f.lapisForm.go(-1);
          if (e.target.closest('[data-lapis-next]')) f.lapisForm.next();
        });
        // Enter in a field before the last step goes to the next step instead of sending the form.
        f.addEventListener('keydown', (e) => {
          if (e.key !== 'Enter' || !e.target.matches('input') || !f.lapisForm.pending()) return;
          e.preventDefault();
          f.lapisForm.next();
        });
      }
      f.lapisForm = { refresh, go, next, pending: () => steps.length > 0 && at() < open().length - 1 };
      refresh();
    })();
    JS;

    /** The view helper (the texts are blocks), the spam traps and upload limits. */
    public function __construct(
        private Cms $cms,
        private SpamGuard $spam,
        private LocaleContext $locales,
        private CspNonce $nonce,
        private LapisConfig $config,
    ) {}

    /**
     * The form, or its success message once it was sent.
     *
     * @param array<string, mixed> $attributes of <x-form> (class, id, …)
     * @param array{errors?: array<string, string>, old?: array<string, mixed>, success?: bool, submitted?: bool, message?: string} $state
     * @param string $markup the site's own fields and button, '' for the ones made from the form's definition
     */
    public function render(Form $form, array $attributes = [], array $state = [], string $markup = ''): string
    {
        $id = "form-{$form->name}";
        $inner = $state['success'] ?? false ? $this->success($form) : $this->form($form, $attributes, $state, $markup);
        $submitted = $state['submitted'] ?? false ? ' data-lapis-form-submitted="' . Html::e($form->name) . '"' : '';

        return "<div class=\"lapis-form\" id=\"{$id}\"{$submitted}>{$inner}</div>";
    }

    /**
     * The <form> with its fields (in their groups), the spam traps, the captcha and the button.
     *
     * @param array<string, mixed> $attributes
     * @param array{errors?: array<string, string>, old?: array<string, mixed>, success?: bool, submitted?: bool, message?: string} $state
     */
    private function form(Form $form, array $attributes, array $state, string $markup): string
    {
        $errors = $state['errors'] ?? [];
        $old = $state['old'] ?? [];
        $action = EditorInjector::PREFIX . '/forms/' . $form->name;

        $formAttributes = [
            ...array_filter(
                $attributes,
                static fn (mixed $v, string $k): bool => ! in_array($k, ['name', 'action', 'method'], strict: true) && is_scalar($v),
                ARRAY_FILTER_USE_BOTH,
            ),
            'method' => 'post',
            'action' => $action,
            // With htmx on the page: swap only the inner children so <x-form> attributes stay intact.
            // The answer in place does not know the site's own markup, so such a form always comes back with its page.
            ...('' === $markup ? ['hx-post' => $action, 'hx-target' => 'this', 'hx-swap' => 'innerHTML', 'hx-select' => 'form > *'] : ['hx-boost' => 'false']),
        ];

        if ($form->hasFiles()) {
            $formAttributes['enctype'] = 'multipart/form-data';
            $formAttributes['hx-encoding'] = 'multipart/form-data';
        }

        $html = '<form' . Html::attributes($formAttributes) . '>';

        $notice = $state['message'] ?? ([] === $errors ? null : translate('lapis.common.please_check_fields_marked_in'));

        if (null !== $notice) {
            $html .= '<p class="form-error" role="alert">' . Html::e($notice) . '</p>';
        }

        $nonce = $this->nonce->current();
        $widget = $this->widget($nonce);
        $traps = $this->traps();

        // Tells the submit handler which language the visitor is in.
        if ($this->locales->isMultilingual()) {
            $traps .= '<input type="hidden" name="_locale" value="' . Html::e($this->locales->current()) . '">';
        }

        if ('' !== $markup) {
            return $html . $this->ownMarkup($form, $old, $errors, $markup, $widget) . "{$traps}</form>";
        }

        $fields = [] === $form->steps ? $this->fields($form, array_keys($form->fields), $old, $errors) : $this->steps($form, $old, $errors);
        $buttons = $this->buttons($form, $widget, $nonce);

        return "{$html}{$fields}{$traps}{$buttons}</form>";
    }

    /** The captcha, with the page's nonce on its scripts. */
    private function widget(?string $nonce): string
    {
        $widget = $this->spam->captcha()?->widget() ?? '';

        if ('' === $widget || null === $nonce || '' === $nonce) {
            return $widget;
        }

        return (string) preg_replace('/<script\b(?![^>]*\bnonce=)/i', '<script nonce="' . Html::e($nonce) . '"', $widget);
    }

    /**
     * The site's own fields and button. An unseen button lets Enter send a form that has none.
     *
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     */
    private function ownMarkup(Form $form, array $old, array $errors, string $markup, string $widget): string
    {
        [$html, $hasSubmit] = OwnMarkup::render($form, $markup, $old, $errors, $widget);

        return $hasSubmit ? $html : "{$html}{$widget}<button type=\"submit\" hidden style=\"display:none\"></button>";
    }

    /**
     * The captcha and the button, with Back and Next in steps, and the script of showWhen and steps when the form uses them.
     * In steps, the captcha and the button belong to the last one: the script hides them before it.
     */
    private function buttons(Form $form, string $widget, ?string $nonce): string
    {
        $stepped = [] !== $form->steps;
        $class = $form->submitClass ? ' class="' . Html::e($form->submitClass) . '"' : '';
        $label = $this->text($form, 'submit', $form->submit ?? translate('lapis.forms.send'), 'span');
        $submit = '<button type="submit"' . $class . ($stepped ? ' data-lapis-final' : '') . ">{$label}</button>";

        $conditional = array_any([...$form->fields, ...$form->groups], static fn (FormField|FieldGroup $part): bool => [] !== $part->showWhen);
        $script = $stepped || $conditional ? '<script' . Html::attributes(['nonce' => '' === $nonce ? null : $nonce]) . '>' . self::SCRIPT . '</script>' : '';

        if (! $stepped) {
            return "{$widget}{$submit}{$script}";
        }

        $back = Html::e(translate('lapis.forms.back'));
        $next = Html::e(translate('lapis.forms.next'));

        return (
            ('' === $widget ? '' : "<div data-lapis-final>{$widget}</div>")
            . "<div class=\"lapis-form-nav\"><button type=\"button\"{$class} data-lapis-back hidden>{$back}</button>"
            . "<button type=\"button\"{$class} data-lapis-next hidden>{$next}</button>{$submit}</div>{$script}"
        );
    }

    /**
     * The step indicator and a <fieldset> per step. All steps show without JavaScript, the script then shows one at a time.
     * The active one is the first with an error, so the visitor sees what to fix.
     *
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     */
    private function steps(Form $form, array $old, array $errors): string
    {
        $active = 0;

        foreach ($form->steps as $i => $step) {
            if (array_intersect($step->fields, array_keys($errors)) === []) {
                continue;
            }

            $active = $i;

            break;
        }

        $items = '';
        $sets = '';

        foreach ($form->steps as $i => $step) {
            $title = Html::e(translate($step->title));
            $current = $i === $active;
            $items .= '<li' . Html::attributes(['aria-current' => $current ? 'step' : null]) . '><span class="lapis-form-step-number">' . ($i + 1) . "</span> {$title}</li>";
            $sets .=
                '<fieldset'
                . Html::attributes([
                    'class' => 'lapis-form-step',
                    'data-lapis-step' => (string) $i,
                    'data-lapis-step-active' => $current,
                    'data-lapis-show-when' => self::when($step->showWhen),
                ])
                . "><legend>{$title}</legend>"
                . $this->fields($form, $step->fields, $old, $errors)
                . '</fieldset>';
        }

        $pattern = translate('lapis.forms.step_of', current: '{current}', total: '{total}');

        return (
            '<ol class="lapis-form-steps" aria-label="'
            . Html::e(translate('lapis.forms.steps'))
            . "\">{$items}</ol>"
            . '<p class="lapis-form-step-status" aria-live="polite" data-lapis-step-of="'
            . Html::e($pattern)
            . '" hidden>'
            . Html::e(translate('lapis.forms.step_of', current: $active + 1, total: count($form->steps)))
            . '</p>'
            . $sets
        );
    }

    /**
     * A showWhen condition for the script, or null when there is none.
     *
     * @param array<string, scalar|list<scalar>> $when
     */
    private static function when(array $when): ?string
    {
        return [] === $when ? null : (string) json_encode($when);
    }

    /**
     * The named fields in their order, each group's in a <div> of its class.
     *
     * @param list<string> $names
     * @param array<string, mixed> $old the typed values
     * @param array<string, string> $errors
     */
    private function fields(Form $form, array $names, array $old, array $errors): string
    {
        $grouped = [];

        foreach ($form->groups as $group) {
            foreach ($group->fields as $name) {
                $grouped[$name] = $group;
            }
        }

        $html = '';
        $done = [];

        foreach ($names as $name) {
            $field = $form->fields[$name] ?? null;
            $group = $grouped[$name] ?? null;

            if (null === $field || array_key_exists($name, $done)) {
                continue;
            }

            if (null === $group) {
                $html .= $this->field($form, $field, $old[$name] ?? null, $errors[$name] ?? null);
                $done[$name] = true;

                continue;
            }

            $html .= '<div' . Html::attributes(['class' => $group->class, 'data-lapis-show-when' => self::when($group->showWhen)]) . '>';

            foreach ($group->fields as $member) {
                $memberField = in_array($member, $names, strict: true) ? $form->fields[$member] ?? null : null;

                if (null !== $memberField) {
                    $html .= $this->field($form, $memberField, $old[$member] ?? null, $errors[$member] ?? null);
                    $done[$member] = true;
                }
            }

            $html .= '</div>';
        }

        return $html;
    }

    /** People never see these: bots fill the first one, and are too fast for the second. */
    private function traps(): string
    {
        return (
            '<div aria-hidden="true" style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden">'
            . '<label>'
            . Html::e(translate('lapis.forms.leave_field_empty'))
            . '<input type="text" name="'
            . SpamGuard::HONEYPOT
            . '" tabindex="-1" autocomplete="off"></label></div>'
            . '<input type="hidden" name="'
            . SpamGuard::STAMP
            . '" value="'
            . Html::e($this->spam->token())
            . '">'
        );
    }

    /** One field: its editable label, its input, its help text and its error. */
    private function field(Form $form, FormField $field, mixed $value, ?string $error): string
    {
        $id = "form-{$form->name}-{$field->name}";
        $label = $this->text($form, "{$field->name}.label", $field->label, 'span', ['class' => 'form-label']);
        $helpInner = $this->helpContent($form, $field);
        $help = '' === $helpInner ? '' : "<small class=\"form-help\" id=\"{$id}-help\">{$helpInner}</small>";
        $errorHtml = null === $error ? '' : "<small class=\"form-error\" id=\"{$id}-error\">" . Html::e($error) . '</small>';
        $described = trim(('' === $help ? '' : "{$id}-help ") . (null === $error ? '' : "{$id}-error"));
        $aria = ['aria-invalid' => null === $error ? null : 'true', 'aria-describedby' => '' === $described ? null : $described];
        $common = ['id' => $id, 'name' => $field->name, 'required' => $field->required, ...$aria];

        $html = match ($field->type) {
            'checkbox' => '<label class="form-check">' . FormControls::checkbox($common, $value) . "{$label}</label>{$help}{$errorHtml}",
            'radio' => '<fieldset class="form-radio" role="radiogroup"'
                . Html::attributes($aria)
                . "><legend>{$label}</legend>"
                . FormControls::radios($field, $value)
                . "</fieldset>{$help}{$errorHtml}",
            default => "<label>{$label}" . FormControls::control($field, $common, $value) . "</label>{$help}{$errorHtml}",
        };

        // Only a conditional field gets a wrapper, for the script to hide.
        return [] === $field->showWhen ? $html : '<div' . Html::attributes(['class' => 'form-field', 'data-lapis-show-when' => self::when($field->showWhen)]) . ">{$html}</div>";
    }

    /** Help text for a field: editable help plus accepted types and max size for File fields. */
    private function helpContent(Form $form, FormField $field): string
    {
        $parts = [];

        if (null !== $field->help) {
            $parts[] = $this->text($form, "{$field->name}.help", $field->help, 'span');
        }

        if ($field instanceof File) {
            $parts[] = Html::e(translate(
                'lapis.forms.file_hint',
                types: strtoupper(implode(', ', $field->accept)),
                mb: min($field->maxMb, $this->config->maxUploadMb),
            ));
        }

        return implode(' · ', $parts);
    }

    /** The message after sending: an editable title and text. */
    private function success(Form $form): string
    {
        $text = $form->successText ?? translate('lapis.forms.have_received_message');
        $title = $this->text($form, 'success_title', $form->successTitle ?? translate('lapis.forms.thank'), 'p', [
            'class' => trim('form-success-title ' . ($form->successTitleClass ?? '')),
        ]);

        return (
            '<div'
            . Html::attributes(['class' => '' === ($form->successClass ?? '') ? null : $form->successClass, 'role' => 'status'])
            . '>'
            . $title
            . ('' === $text ? '' : $this->text($form, 'success_text', $text, 'p'))
            . '</div>'
        );
    }

    /**
     * An editable text of the form (block "form.{name}.{key}").
     *
     * @param array<string, mixed> $attributes
     */
    private function text(Form $form, string $key, string $default, string $tag, array $attributes = []): string
    {
        $block = $this->cms->blockView("form.{$form->name}.{$key}", 'text', true, ['tag' => $tag, ...$attributes]);
        $inner = $block->showDefault() ? Html::e(translate($default)) : $block->html();

        return $block->open() . $inner . $block->close();
    }
}
