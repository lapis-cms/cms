<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Auth\Auth;
use Lapis\Http\SecurityHeaders;
use Lapis\View\EditorInjector;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Redirect;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function ltrim;
use function rawurlencode;
use function Tempest\Container\get;

/**
 * Only signed-in editors may see these pages; others go to the login page.
 *
 *   pages/internal/_middleware.php:  return [new RequireEditor()];
 */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class RequireEditor implements HttpMiddleware
{
    /** Lets signed-in editors through; sends others to the login page. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $signedIn = get(Auth::class)->check();

        if ($signedIn) {
            return SecurityHeaders::replace($next($request), 'Cache-Control', 'private, no-store');
        }

        return new Redirect(EditorInjector::PREFIX . '/login?redirect=' . rawurlencode('/' . ltrim($request->path, characters: '/')));
    }
}
