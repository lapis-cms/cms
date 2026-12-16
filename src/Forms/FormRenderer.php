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

use function array_filter;
use function array_key_exists;
use function implode;
use function in_array;
use function is_scalar;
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
// @mago-expect lint:cyclomatic-complexity,kan-defect one form's HTML with its editable texts; the inputs themselves are in FormControls.
#[Singleton]
final readonly class FormRenderer
{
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
     */
    public function render(Form $form, array $attributes = [], array $state = []): string
    {
        $id = "form-{$form->name}";
        $inner = $state['success'] ?? false ? $this->success($form) : $this->form($form, $attributes, $state);
        $submitted = $state['submitted'] ?? false ? ' data-lapis-form-submitted="' . Html::e($form->name) . '"' : '';

        return "<div class=\"lapis-form\" id=\"{$id}\"{$submitted}>{$inner}</div>";
    }

    /**
     * The <form> with its fields (in their groups), the spam traps, the captcha and the button.
     *
     * @param array<string, mixed> $attributes
     * @param array{errors?: array<string, string>, old?: array<string, mixed>, success?: bool, submitted?: bool, message?: string} $state
     */
    private function form(Form $form, array $attributes, array $state): string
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
            'hx-post' => $action,
            'hx-target' => 'this',
            'hx-swap' => 'innerHTML',
            'hx-select' => 'form > *',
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

        $html .= $this->fields($form, $old, $errors) . $this->traps();

        // Tells the submit handler which language the visitor is in.
        if ($this->locales->isMultilingual()) {
            $html .= '<input type="hidden" name="_locale" value="' . Html::e($this->locales->current()) . '">';
        }

        $widget = $this->spam->captcha()?->widget() ?? '';
        $nonce = $this->nonce->current();

        if ('' !== $widget && null !== $nonce && '' !== $nonce) {
            $widget = (string) preg_replace('/<script\b(?![^>]*\bnonce=)/i', '<script nonce="' . Html::e($nonce) . '"', $widget);
        }

        $html .= $widget;

        $button = $this->text($form, 'submit', $form->submit ?? translate('lapis.forms.send'), 'span');
        $html .= '<button type="submit"' . ($form->submitClass ? ' class="' . Html::e($form->submitClass) . '"' : '') . '>' . $button . '</button>';

        return "{$html}</form>";
    }

    /**
     * The fields in their order, each group's in a <div> of its class.
     *
     * @param array<string, mixed> $old the typed values
     * @param array<string, string> $errors
     */
    private function fields(Form $form, array $old, array $errors): string
    {
        $grouped = [];

        foreach ($form->groups as $group) {
            foreach ($group->fields as $name) {
                $grouped[$name] = $group;
            }
        }

        $html = '';
        $done = [];

        foreach ($form->fields as $name => $field) {
            $group = $grouped[$name] ?? null;

            if (array_key_exists($name, $done)) {
                continue;
            }

            if (null === $group) {
                $html .= $this->field($form, $field, $old[$name] ?? null, $errors[$name] ?? null);
                $done[$name] = true;

                continue;
            }

            $html .= '<div class="' . Html::e($group->class) . '">';

            foreach ($group->fields as $member) {
                $memberField = $form->fields[$member] ?? null;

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

        return match ($field->type) {
            'checkbox' => '<label class="form-check">' . FormControls::checkbox($common, $value) . "{$label}</label>{$help}{$errorHtml}",
            'radio' => '<fieldset class="form-radio" role="radiogroup"'
                . Html::attributes($aria)
                . "><legend>{$label}</legend>"
                . FormControls::radios($field, $value)
                . "</fieldset>{$help}{$errorHtml}",
            default => "<label>{$label}" . FormControls::control($field, $common, $value) . "</label>{$help}{$errorHtml}",
        };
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
