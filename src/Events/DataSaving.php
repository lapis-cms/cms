<?php

declare(strict_types=1);

namespace Lapis\Events;

/**
 * A validated record of a data table is about to be created or updated. A
 * handler that rejects it calls fail(): nothing is written and the save throws
 * DataValidationFailed (the Data API answers 422 with the messages).
 */
final class DataSaving
{
    /** @var array<string, string> by column, '_' for a message of the whole record */
    public private(set) array $failures = [];

    /**
     * @param string $action created | updated
     * @param array<string, mixed> $values the clean values (only the changed columns when updating)
     * @param array<string, mixed>|null $before the stored record when updating
     */
    public function __construct(
        public readonly string $table,
        public readonly string $action,
        public readonly array $values,
        public readonly ?array $before = null,
    ) {}

    /** Stops the save with this message, shown at the column or, without one, for the whole record. */
    public function fail(string $message, ?string $field = null): void
    {
        $this->failures[$field ?? '_'] = $message;
    }
}
