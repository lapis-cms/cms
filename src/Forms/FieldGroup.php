<?php

declare(strict_types=1);

namespace Lapis\Forms;

/** Fields shown side by side, wrapped in <div class="$class">: new FieldGroup(['name', 'email'], class: 'two'). */
final readonly class FieldGroup
{
    /** The fields shown side by side, and the class of their wrapper. */
    public function __construct(
        /** @var list<string> field names */
        public array $fields,
        public string $class,
    ) {}
}
