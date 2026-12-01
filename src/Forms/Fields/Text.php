<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A single line of text. */
final class Text extends FormField
{
    /** A one-line text input: its label, whether it is required, its longest length, a placeholder, a help text, and the browser's autocomplete hint. */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(string $label, bool $required = false, ?int $max = null, ?string $placeholder = null, ?string $help = null, ?string $autocomplete = null)
    {
        parent::__construct('text', $label, $required, $max, $placeholder, $help, autocomplete: $autocomplete);
    }
}
