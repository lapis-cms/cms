<?php

declare(strict_types=1);

namespace Lapis\Forms;

/** Fields shown side by side, wrapped in <div class="$class">: new FieldGroup(['name', 'email'], class: 'two'). */
final readonly class FieldGroup
{
    /** The fields shown side by side, the class of their wrapper, and when they are shown (see FormField::showWhen). */
    public function __construct(
        /** @var list<string> field names */
        public array $fields,
        public string $class,
        /** @var array<string, scalar|list<scalar>> */
        public array $showWhen = [],
    ) {}
}
