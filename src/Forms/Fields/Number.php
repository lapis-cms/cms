<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A number. */
final class Number extends FormField
{
    /**
     * A number input: its label, whether it is required, and a help text.
     *
     * @param array<string, scalar|list<scalar>> $showWhen shown and validated only when the other fields match (see FormField)
     */
    public function __construct(string $label, bool $required = false, ?string $help = null, array $showWhen = [])
    {
        parent::__construct('number', $label, $required, 30, null, $help, showWhen: $showWhen);
    }
}
