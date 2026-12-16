<?php

declare(strict_types=1);

namespace Lapis\Forms;

/**
 * One step of a multi-step form: its title and its fields, by name.
 *
 *   steps: [new Step('Your details', ['name', 'email']), new Step('Company', ['company'], showWhen: ['type' => 'business'])]
 *
 * @api
 */
final readonly class Step
{
    /** The step's title, its fields, and when it is shown (see FormField::showWhen). */
    public function __construct(
        public string $title,
        /** @var list<string> field names */
        public array $fields,
        /** @var array<string, scalar|list<scalar>> */
        public array $showWhen = [],
    ) {}
}
