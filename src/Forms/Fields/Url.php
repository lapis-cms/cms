<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** A full web address (https://…). */
final class Url extends FormField
{
    /**
     * A web address input: its label, whether it is required, a placeholder, and a help text.
     *
     * @param array<string, scalar|list<scalar>> $showWhen shown and validated only when the other fields match (see FormField)
     */
    public function __construct(string $label, bool $required = false, ?string $placeholder = null, ?string $help = null, array $showWhen = [])
    {
        parent::__construct('url', $label, $required, 500, $placeholder, $help, autocomplete: 'url', showWhen: $showWhen);
    }
}
