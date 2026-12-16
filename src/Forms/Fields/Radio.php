<?php

declare(strict_types=1);

namespace Lapis\Forms\Fields;

use Lapis\Forms\FormField;

/** One of a few options, all shown. */
final class Radio extends FormField
{
    /**
     * @param array<array-key, string> $options value => label (PHP turns a numeric value into an int key)
     * @param array<string, scalar|list<scalar>> $showWhen shown and validated only when the other fields match (see FormField)
     */
    public function __construct(string $label, array $options, bool $required = false, ?string $help = null, array $showWhen = [])
    {
        parent::__construct('radio', $label, $required, help: $help, options: $options, showWhen: $showWhen);
    }
}
