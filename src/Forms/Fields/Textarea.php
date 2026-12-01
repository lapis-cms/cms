<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** Text on several lines. */
final class Textarea extends FormField
{
    /** A text area: its label, whether it is required, its height in rows, its longest length, a placeholder, and a help text. */
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the label is needed.
    public function __construct(string $label, bool $required = false, int $rows = 4, ?int $max = null, ?string $placeholder = null, ?string $help = null)
    {
        parent::__construct('textarea', $label, $required, $max, $placeholder, $help, rows: $rows);
    }
}
