<?php

declare(strict_types=1);

namespace Lapis\Data\Columns;

use Lapis\Data\Column;

use function array_values;
use function ltrim;
use function strtolower;
use function trim;

/** A file from the media library (its URL). */
final class File extends Column
{
    /**
     * A file column (an address from the media library): its label, allowed extensions (lowercase, without dot), whether it is required, and a help text.
     *
     * @param list<string> $extensions
     */
    public function __construct(string $label, array $extensions = [], bool $required = false, ?string $help = null)
    {
        $normalized = [];

        foreach ($extensions as $ext) {
            $clean = strtolower(ltrim(trim($ext), characters: '.'));

            if ('' !== $clean) {
                $normalized[] = $clean;
            }
        }

        parent::__construct('file', $label, $required, help: $help, extensions: array_values($normalized));
    }
}
