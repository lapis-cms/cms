<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Forms\Fields\File;
use Lapis\Support\Html;
use Lapis\Validation\ValueType;

use function array_map;
use function implode;
use function in_array;
use function is_scalar;
use function Tempest\Intl\translate;

/**
 * The input of a form field: its element with the typed value, without the
 * label, help and error around it (FormRenderer adds those).
 *
 * @internal
 */
final class FormControls
{
    /**
     * A checkbox, ticked when the typed value is yes.
     *
     * @param array<string, mixed> $common id, name, required and the aria attributes
     */
    public static function checkbox(array $common, mixed $value): string
    {
        return '<input' . Html::attributes([...$common, 'type' => 'checkbox', 'value' => '1', 'checked' => ValueType::yes($value)]) . '>';
    }

    /** The radio buttons of the field's options, each in its label. */
    public static function radios(FormField $field, mixed $value): string
    {
        $options = '';

        foreach ($field->options as $optionValue => $optionLabel) {
            $checked = is_scalar($value) && (string) $value === (string) $optionValue;
            $input = Html::attributes(['type' => 'radio', 'name' => $field->name, 'value' => (string) $optionValue, 'required' => $field->required, 'checked' => $checked]);
            $options .= '<label class="form-check"><input' . $input . '> ' . Html::e(translate($optionLabel)) . '</label>';
        }

        return $options;
    }

    /**
     * A text area, a select or an input of the field's type.
     *
     * @param array<string, mixed> $common id, name, required and the aria attributes
     */
    public static function control(FormField $field, array $common, mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : null;
        $placeholder = null === $field->placeholder ? null : translate($field->placeholder);

        return match ($field->type) {
            'textarea' => '<textarea'
                . Html::attributes([...$common, 'rows' => (string) $field->rows, 'maxlength' => self::max($field), 'placeholder' => $placeholder])
                . '>'
                . Html::e($text ?? '')
                . '</textarea>',
            'select' => '<select' . Html::attributes($common) . '>' . self::options($field, $text) . '</select>',
            'file' => '<input'
                . Html::attributes([
                    ...$common,
                    'type' => 'file',
                    'accept' =>
                        $field instanceof File && [] !== $field->accept
                            ? implode(',', array_map(static fn (string $ext): string => ".{$ext}", $field->accept))
                            : null,
                ])
                . '>',
            default => '<input'
                . Html::attributes([
                    ...$common,
                    'type' => $field->type,
                    'value' => $text,
                    'maxlength' => in_array($field->type, ['number', 'date'], strict: true) ? null : self::max($field),
                    'placeholder' => $placeholder,
                    'autocomplete' => $field->autocomplete,
                ])
                . '>',
        };
    }

    /** A select's empty first option ("Choose…") and the field's options, the typed one selected. */
    private static function options(FormField $field, ?string $value): string
    {
        $html = '<option value="">' . Html::e(translate('lapis.forms.choose')) . '</option>';

        foreach ($field->options as $optionValue => $optionLabel) {
            $selected = null !== $value && $value === (string) $optionValue;
            $html .= '<option' . Html::attributes(['value' => (string) $optionValue, 'selected' => $selected]) . '>' . Html::e(translate($optionLabel)) . '</option>';
        }

        return $html;
    }

    /** The field's longest length as an attribute value, or null. */
    private static function max(FormField $field): ?string
    {
        return null === $field->max ? null : (string) $field->max;
    }
}
