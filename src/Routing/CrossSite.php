<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/**
 * Lets other sites and servers call this function (webhooks, public APIs).
 * Without it, POST/PUT/PATCH/DELETE must come from this site (Sec-Fetch-Site),
 * like Tempest's own cross-site protection. Verify such callers yourself
 * (a signature or a key).
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final readonly class CrossSite {}
