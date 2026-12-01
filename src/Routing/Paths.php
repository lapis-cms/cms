<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/**
 * Lists the parameters of a dynamic page, for the sitemap:
 *
 *   // pages/products/[slug].php
 *   $paths = #[Paths] fn ($cms) => array_map(fn ($p) => ['slug' => $p['slug']], $cms->data('products')->get());
 */
#[Attribute(Attribute::TARGET_FUNCTION)]
final readonly class Paths {}
