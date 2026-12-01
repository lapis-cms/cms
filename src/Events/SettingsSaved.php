<?php

declare(strict_types=1);

namespace Lapis\Events;

/** Global settings were saved. $keys: the keys that were part of the save. */
final readonly class SettingsSaved
{
    /** @param list<string> $keys */
    public function __construct(
        public array $keys,
    ) {}
}
