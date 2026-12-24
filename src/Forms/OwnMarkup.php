<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Dom\Element;
use Dom\HTMLDocument;
use Lapis\Forms\Fields\File;
use Lapis\Support\Html;

use function array_last;
use function is_scalar;
use function strtolower;
use function Tempest\Intl\translate;
use function trim;

use const LIBXML_NOERROR;

/**
 * The fields a site wrote itself, between the tags of <x-form>. After an error it puts back what the
 * visitor typed and shows each field's error after its input, which it finds by the field's name.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect one small method per kind of input that takes a value or an error.
final class OwnMarkup
{
    /**
     * The markup with the typed values and the errors. An error of a field that is not in the markup comes first, so it is never lost.
     *
     * @param array<string, mixed> $old
     * @param array<string, string> $errors
     */
    public static function fill(Form $form, string $markup, array $old, array $errors): string
    {
        $document = HTMLDocument::createFromString("<!DOCTYPE html><body>{$markup}</body>", LIBXML_NOERROR);
        $lost = '';

        foreach ($form->fields as $name => $field) {
            // A field's name has letters, digits and underscores only (Form checks it).
            $inputs = self::elements($document, "[name=\"{$name}\"]");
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

        return $lost . ($document->body->innerHTML ?? '');
    }

    /** Puts a typed value into an input, a text area, a select, a checkbox or a radio button. */
    private static function setValue(Element $input, mixed $value): void
    {
        $text = is_scalar($value) ? (string) $value : '';
        $tag = strtolower($input->localName);
        $type = 'input' === $tag ? strtolower(trim($input->getAttribute('type') ?? 'text')) : $tag;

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

    /** @param non-empty-list<Element> $inputs of one field: the error goes after the last one */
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
        $last->parentNode?->insertBefore($message, $last->nextSibling);
    }
}
