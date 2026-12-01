<?php

declare(strict_types=1);

namespace Lapis\Data;

use RuntimeException;

use function array_keys;
use function array_map;
use function implode;

final class DataValidationFailed extends RuntimeException
{
    /** @param array<string, string> $errors by column */
    public function __construct(
        public readonly array $errors,
    ) {
        parent::__construct('Invalid data: ' . implode(', ', array_map(static fn (string $k, string $v): string => "{$k}: {$v}", array_keys($errors), $errors)));
    }
}
