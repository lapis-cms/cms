<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

/** The id of a record of another data table: new Reference('Category', table: 'categories'). */
final class Reference extends Column
{
    // @mago-expect lint:excessive-parameter-list a definition, written with named arguments like a Tempest config: only the caption and the table are needed.
    /**
     * @param string $caption the column's label in the editor
     * @param string $table the data table it points at
     * @param ?string $label the target's column shown in pickers (its title column when null)
     * @param bool $nullable false is the same as required: true
     */
    public function __construct(
        string $caption,
        string $table,
        ?string $label = null,
        bool $required = false,
        bool $nullable = true,
        bool $index = false,
        ?string $help = null,
    ) {
        parent::__construct('reference', $caption, $required || ! $nullable, index: $index, help: $help, table: $table, display: $label);
    }
}
