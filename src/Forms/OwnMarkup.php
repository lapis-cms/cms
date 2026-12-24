<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Dom\Element;
use Dom\HTMLDocument;
use Lapis\Forms\Fields\File;
use Lapis\Support\Html;

use function array_last;
use function bin2hex;
use function in_array;
use function is_scalar;
use function random_bytes;
use function str_replace;
use function strtolower;
use function Tempest\Intl\translate;
use function trim;

use const LIBXML_NOERROR;

/**
 * The fields a site wrote itself, between the tags of <x-form>. After an error it puts back what the
 * visitor typed and shows each field's error after its input (or wrapping label), which it finds by the
 * field's name. It also places a captcha widget right before the first submit button.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect one small method per kind of input, error or submit button.
final class OwnMarkup
{
    /** Input types that never take a visitor's value or an inline error. */
    private const array IGNORED_INPUT_TYPES = ['hidden', 'submit', 'button', 'reset', 'image'];

    /**
     * The markup with the typed values, the errors and the captcha, and whether it has a submit button.
     * An error of a field that is not in the markup comes first, so it is never lost.
     *
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     * @return array{0: string, 1: bool}
     */
    public static function render(Form $form, string $markup, array $old, array $errors, string $widget = ''): array
    {
        $document = HTMLDocument::createFromString("<!DOCTYPE html><body>{$markup}</body>", LIBXML_NOERROR);
        $submit = self::firstSubmit($document);
        $submitted = [] !== $old || [] !== $errors;

        // Avoid re-serialising the site's HTML when there is nothing to fill or insert.
        if (! $submitted && ('' === $widget || null === $submit)) {
            return [$markup, null !== $submit];
        }

        $lost = '';

        foreach ($submitted ? $form->fields : [] as $name => $field) {
            $inputs = self::inputs($document, $name);
            $error = $errors[$name] ?? null;

            if ([] === $inputs) {
                $lost .= null === $error ? '' : '<p class="form-error" role="alert">' . Html::e(translate($field->label) . ': ' . $error) . '</p>';

                continue;
            }

            // A browser does not take a file back.
            foreach ($field instanceof File ? [] : $inputs as $input) {
                self::setValue($input, $old[$name] ?? null);
            }

            if (null !== $error) {
                self::showError($document, $inputs, "form-{$form->name}-{$name}-error", $error);
            }
        }

        $marker = null;

        if ('' !== $widget && null !== $submit) {
            // Swap a unique comment after serialisation so the captcha HTML stays verbatim.
            $marker = 'lapis-captcha-' . bin2hex(random_bytes(12));
            $submit->parentNode?->insertBefore($document->createComment($marker), $submit);
        }

        $html = $document->body->innerHTML ?? '';

        if (null !== $marker) {
            $html = str_replace("<!--{$marker}-->", $widget, $html);
        }

        return [$lost . $html, null !== $submit];
    }

    /**
     * Editable controls of a field, skipping buttons, image inputs and hidden fields.
     *
     * @return list<Element>
     */
    private static function inputs(HTMLDocument $document, string $name): array
    {
        $found = [];

        // A field's name has letters, digits and underscores only (Form checks it).
        foreach (self::elements($document, "input[name=\"{$name}\"], select[name=\"{$name}\"], textarea[name=\"{$name}\"]") as $element) {
            $type = 'input' === strtolower($element->localName) ? strtolower(trim($element->getAttribute('type') ?? 'text')) : null;

            if (null !== $type && in_array($type, self::IGNORED_INPUT_TYPES, strict: true)) {
                continue;
            }

            $found[] = $element;
        }

        return $found;
    }

    /** Puts a typed value into an input, a text area, a select, a checkbox or a radio button. */
    private static function setValue(Element $input, mixed $value): void
    {
        $tag = strtolower($input->localName);
        $type = 'input' === $tag ? strtolower(trim($input->getAttribute('type') ?? 'text')) : $tag;

        // Passwords and file paths are never echoed back into the page.
        if ('password' === $type || 'file' === $type) {
            return;
        }

        $text = is_scalar($value) ? (string) $value : '';

        match ($type) {
            'checkbox', 'radio' => $input->toggleAttribute('checked', '' !== $text && $text === ($input->getAttribute('value') ?? 'on')),
            'select' => self::choose($input, $text),
            'textarea' => $input->textContent = $text,
            default => $input->setAttribute('value', $text),
        };
    }

    /** Selects the option of the typed value. */
    private static function choose(Element $select, string $value): void
    {
        foreach (self::elements($select, 'option') as $option) {
            $option->toggleAttribute('selected', $value === ($option->getAttribute('value') ?? trim($option->textContent ?? '')));
        }
    }

    /** @return list<Element> */
    private static function elements(HTMLDocument|Element $in, string $selector): array
    {
        $found = [];

        foreach ($in->querySelectorAll($selector) as $node) {
            if (! $node instanceof Element) {
                continue;
            }

            $found[] = $node;
        }

        return $found;
    }

    /** @param non-empty-list<Element> $inputs of one field: the error goes after the last one (or its wrapping label) */
    private static function showError(HTMLDocument $document, array $inputs, string $id, string $error): void
    {
        foreach ($inputs as $input) {
            $input->setAttribute('aria-invalid', 'true');
            $input->setAttribute('aria-describedby', trim(($input->getAttribute('aria-describedby') ?? '') . " {$id}"));
        }

        $message = $document->createElement('small');
        $message->setAttribute('class', 'form-error');
        $message->setAttribute('id', $id);
        $message->textContent = $error;

        $last = array_last($inputs);
        // Keep the error outside a wrapping label so it does not split the control from its text or enter its accessible name.
        $after = $last->closest('label') ?? $last;
        $after->parentNode?->insertBefore($message, $after->nextSibling);
    }

    /** The first submit button in document order, or null when the markup has none. */
    private static function firstSubmit(HTMLDocument $document): ?Element
    {
        foreach (self::elements($document, 'button, input') as $element) {
            $type = strtolower(trim($element->getAttribute('type') ?? ''));
            // A button sends the form unless its type says otherwise.
            $submits = 'button' === strtolower($element->localName) ? 'button' !== $type && 'reset' !== $type : 'submit' === $type || 'image' === $type;

            if ($submits) {
                return $element;
            }
        }

        return null;
    }
}
