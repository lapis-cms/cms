<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Http\PassThroughExceptionRenderer;
use Lapis\View\EditorInjector;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function ltrim;
use function rawurlencode;
use function Tempest\Container\get;
use function Tempest\Intl\translate;

/**
 * Only signed-in users with this role (admins always pass):
 *
 *   pages/internal/_middleware.php:  return [new RequireRole(Role::Admin)];
 *   $save = #[Post, Middleware(new RequireRole(Role::Admin))] function () { … };
 *
 * Guests go to the login page; signed-in users without the role get 403.
 */
#[SkipDiscovery]
final readonly class RequireRole implements HttpMiddleware
{
    /** The role the pages need. */
    public function __construct(
        private Role $role,
    ) {}

    /** Lets users with the role through; others get the login page or a 403. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $auth = get(Auth::class);
        $role = $auth->role();

        if (null === $role) {
            return new Redirect(EditorInjector::PREFIX . '/login?redirect=' . rawurlencode('/' . ltrim($request->path, characters: '/')));
        }

        if ($role !== $this->role && Role::Admin !== $role) {
            return PassThroughExceptionRenderer::mark(new GenericResponse(Status::FORBIDDEN, translate('lapis.common.only_admins_can'), ['Cache-Control' => 'no-store']));
        }

        return $next($request)->addHeader('Cache-Control', 'private, no-store');
    }
}
