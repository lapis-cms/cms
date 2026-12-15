<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\LapisConfig;
use Lapis\View\EditorInjector;
use Override;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;
use Tempest\Support\Priority;

use function str_starts_with;

/** The IP allow-list (EDITOR_ALLOWED_IPS): everything under /_lapis answers 403 to other clients. */
#[Priority(Priority::HIGHEST)]
final readonly class EditorIpGuard implements HttpMiddleware
{
    /** The editor's own routes' allow-list. */
    public function __construct(
        private LapisConfig $config,
    ) {}

    /** 403 for a disallowed client, else on. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $editorRoute = EditorInjector::PREFIX === $request->path || str_starts_with($request->path, EditorInjector::PREFIX . '/');

        if (! $editorRoute) {
            return $next($request);
        }

        $allowed = IpAllowList::allows($this->config->editorAllowedIps, $request->ip);

        if (! $allowed) {
            return PassThroughExceptionRenderer::mark(new GenericResponse(
                status: Status::FORBIDDEN,
                body: 'Forbidden',
                headers: ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store'],
            ));
        }

        return $next($request);
    }
}
