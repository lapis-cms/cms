<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/**
 * Caches what a #[Get] loader returns (per route parameters and query):
 *
 *   $load = #[Get, Cached(ttl: 600)] fn () => ['weather' => $api->fetch()];   // an external API, 10 minutes
 *   $load = #[Get, Cached(tables: ['products'])] fn ($cms) => …;              // until a record changes
 *
 * With tables, any change in those tables empties it; without ttl it lives until then.
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final readonly class Cached
{
    /** @param list<string> $tables */
    public function __construct(
        public ?int $ttl = null,
        public array $tables = [],
    ) {}
}
