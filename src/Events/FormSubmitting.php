<?php

declare(strict_types=1);

namespace Lapis\Events;

/**
 * A validated form submission is about to be stored and mailed (spam never gets
 * here). A handler that rejects it (a duplicate, a custom spam rule) calls
 * fail(): nothing is stored or sent, and the visitor sees the message.
 */
final class FormSubmitting
{
    /** @var array<string, string> by field, '' for a message of the whole form */
    public private(set) array $failures = [];

    /** @param array<string, mixed> $values the validated values */
    public function __construct(
        public readonly string $form,
        public readonly array $values,
    ) {}

    /** Rejects the submission with this message, shown at the field or, without one, above the form. */
    public function fail(string $message, ?string $field = null): void
    {
        $this->failures[$field ?? ''] = $message;
    }
}
