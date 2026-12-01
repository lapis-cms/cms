<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Lapis\Content\Page;

final readonly class ResolvedPage
{
    /** The page (a record, or a virtual one), the template that renders it, the route's parameters, and the route. */
    public function __construct(
        public Page $page,
        public string $template,
        /** @var array<string, string> */
        public array $params = [],
        public ?FileRoute $route = null,
    ) {}
}
