<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;
use Tempest\Router\HttpMiddleware;

/**
 * Middleware for one function of a page file, after the folders' _middleware.php:
 *
 *   $send = #[Post, Middleware(new RateLimit(5, 600))] function () { … };
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
final readonly class Middleware
{
    /** The middleware: an object, or a class the container makes. */
    public function __construct(
        public HttpMiddleware|string $middleware,
    ) {}
}
