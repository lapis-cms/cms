<?php

declare(strict_types=1);

namespace Lapis\Events;

/** A visitor sent a form (spam is never reported). */
final readonly class FormSubmitted
{
    /** @param array<string, mixed> $values */
    public function __construct(
        public string $form,
        public int $id,
        public array $values,
    ) {}
}
