<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Closure;

/**
 * @internal A page file ready to answer a request: the resolved page, the
 * functions the file defines (#[Get], #[Post] …), the view data, and for a
 * template the template after its setup block ran. A route file (RouteFile)
 * has no template: its functions' results are the response.
 */
final readonly class PageFile
{
    /** The resolved page and its file's functions; $prepared is the template's setup, null for a route file. */
    public function __construct(
        public ResolvedPage $resolved,
        public Handlers $handlers,
        /** @var array<string, mixed> page, params, site, cms */
        public array $data,
        /** @var array{0: string, 1: array<string, mixed>}|null the template and its setup block's variables; null for a route file */
        public ?array $prepared,
    ) {}

    /**
     * Whether the file is a route file: a function, no template.
     *
     * @mutation-free
     */
    public function isRouteFile(): bool
    {
        return null === $this->prepared;
    }

    /** The #[Get] function: a template's data loader, a route file's answer to GET. */
    public function loader(): ?Closure
    {
        return $this->handlers->for('GET');
    }
}
