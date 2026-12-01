<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Content\Preview;
use Lapis\Content\ScheduledPublishing;
use Lapis\Routing\ApiKey;
use Lapis\Routing\FileRouter;
use Lapis\Routing\Handlers;
use Lapis\Routing\PageMiddleware;
use Lapis\Routing\PageResponder;
use Lapis\View\PageRenderer;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Status;
use Tempest\Router\Delete;
use Tempest\Router\Get;
use Tempest\Router\Options;
use Tempest\Router\Patch;
use Tempest\Router\Post;
use Tempest\Router\PreventCrossSiteRequestsMiddleware;
use Tempest\Router\Put;
use Tempest\Router\Query;

use function array_unique;
use function array_values;
use function implode;
use function is_string;
use function parse_url;
use function str_ends_with;
use function trim;

use const PHP_URL_QUERY;

/**
 * The catch-all routes: every request a page file answers. GET is served from
 * the page cache when it can be; other methods pass the cross-site check
 * (#[CrossSite], #[ApiKey] and Cors origins aside). PageRenderer renders,
 * PageResponder calls the page's functions.
 */
// @mago-expect lint:cyclomatic-complexity the catch-all page route: cache, preview, cross-site and method checks before the responder.
final readonly class PageController
{
    /** The router and the services a page request goes through. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private FileRouter $router,
        private Auth $auth,
        private PageCache $cache,
        private PageMiddleware $middleware,
        private PageCacheRules $cacheRules,
        private ScheduledPublishing $schedules,
        private Preview $preview,
        private CrossOrigin $crossOrigin,
        private PageRenderer $pages,
        private PageResponder $responder,
    ) {}

    /** The home page. */
    #[Get('/')]
    public function home(Request $request): Response
    {
        return $this->show($request, '');
    }

    /** A page, from the page cache when it may be. */
    #[Get('/{path:.+}')]
    public function show(Request $request, string $path): Response
    {
        $this->cacheRules->reset();

        // Hosts without cron: due scheduled publishing runs before the page cache is read.
        $this->schedules->runIfDue();

        // A preview link shows the drafts: activated before the page renders.
        /** @var mixed $token */
        $token = $request->query['preview'] ?? null;
        $previewing = $this->preview->activate(is_string($token) ? $token : null, $path);
        $response = $this->middleware->run(
            $request,
            $path,
            fn (Request $request): Response => $this->page($request, $path),
        );

        return $previewing
            ? $response->addHeader('X-Robots-Tag', 'noindex, nofollow')->addHeader('Cache-Control', 'private, no-store')
            : $response;
    }

    // Other methods go to the functions in the page files (#[Post] …). Lapis checks
    // cross-site requests itself, per function: #[CrossSite] lets webhooks in.
    /** A non-GET request to the home page (see action()). */
    #[Post('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Put('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Patch('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Delete('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Options('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Query('/', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function homeAction(Request $request): Response
    {
        return $this->action($request, '');
    }

    /** A non-GET request: the handler its page or route file has for the method. */
    #[Post('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Put('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Patch('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Delete('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Options('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    #[Query('/{path:.+}', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function action(Request $request, string $path): Response
    {
        $this->cacheRules->reset();
        $this->crossOrigin->reset();
        $this->preview->activate(null, $path);

        return $this->middleware->run($request, $path, function (Request $request) use ($path): Response {
            $resolved = $this->router->resolve($path);

            if (null === $resolved) {
                return $this->pages->notFound($request, $path);
            }

            $file = $this->pages->file($resolved);
            $handler = $file->handlers->for($request->method->value);

            $allowed = $file->isRouteFile() ? $file->handlers->allowed() : array_values(array_unique(['GET', 'HEAD', ...$file->handlers->allowed()]));

            // OPTIONS without an own function: the methods the path answers (a Cors middleware answers preflights before this).
            if (null === $handler && 'OPTIONS' === $request->method->value) {
                return new GenericResponse(Status::NO_CONTENT, '', ['Allow' => implode(', ', array_values(array_unique([...$allowed, 'OPTIONS'])))]);
            }

            if (null === $handler) {
                return PassThroughExceptionRenderer::mark(new GenericResponse(Status::METHOD_NOT_ALLOWED, 'Method not allowed', ['Allow' => implode(', ', $allowed)]));
            }

            // A function with #[ApiKey] checks the caller in respond(); an origin
            // listed in a Cors middleware counts as the site's own.
            $trusted = $this->crossOrigin->trusts($request->headers->get('origin'));

            $blocked =
                ! self::isSafe($request) && ! Handlers::allowsCrossSite($handler) && Handlers::apiKeyOf($handler) === null && ! $trusted && ! CrossOrigin::sameSite($request);

            if ($blocked) {
                return PassThroughExceptionRenderer::mark(new GenericResponse(Status::FORBIDDEN, 'Cross-site request blocked'));
            }

            return $this->responder->through($file, $handler, $request);
        });
    }

    /** Renders a page, caching it when it may be. */
    private function page(Request $request, string $path): Response
    {
        // Canonical URLs: no trailing slash (preserve query parameters).
        if ('' !== $path && str_ends_with($request->path, '/')) {
            return self::canonicalRedirect($request, $path);
        }

        $cacheable =
            $this->cache->enabled() && [] === $request->query && $request->headers->get('hx-request') === null && ! $this->auth->check() && $this->cacheRules->allows($request);

        $html = $cacheable ? $this->cache->get($path) : null;

        if (null !== $html) {
            return new Ok($html)
                ->addHeader('X-Lapis-Cache', 'hit')
                ->addHeader('Vary', 'HX-Request');
        }

        $resolved = $this->router->resolve($path);

        if (null === $resolved) {
            return $this->pages->notFound($request, $path);
        }

        $file = $this->pages->file($resolved);
        $loader = $file->loader();

        // A route file: its GET function answers (never from the page cache).
        if ($file->isRouteFile()) {
            return (
                null === $loader
                    ? PassThroughExceptionRenderer::mark(new GenericResponse(Status::METHOD_NOT_ALLOWED, 'Method not allowed', ['Allow' => implode(
                        ', ',
                        $file->handlers->allowed(),
                    )]))
                    : $this->responder->through($file, $loader, $request)
            );
        }

        // A template; a #[Get] function in it loads its data.
        $response = null === $loader
            ? new Ok($this->pages->render($resolved, prepared: $file->prepared))
            : $this->responder->through($file, $loader, $request);

        $body = $response instanceof Ok ? $response->body : null;

        $store = $cacheable && is_string($body) && $response->getHeader('Cache-Control') === null;

        if ($store) {
            $this->cache->put($path, $body, $this->cacheRules->ttl);
        }

        return $response->addHeader('Vary', 'HX-Request');
    }

    /** Canonical redirect without a trailing slash, preserving any query string. */
    private static function canonicalRedirect(Request $request, string $path): Redirect
    {
        $query = (string) parse_url($request->uri, PHP_URL_QUERY);
        $target = '/' . trim($path, characters: '/') . ('' === $query ? '' : "?{$query}");

        return new Redirect($target, permanent: true);
    }

    /**
     * QUERY is read-only like GET: no cross-site check (browsers preflight it anyway, see Cors).
     *
     * @pure
     */
    private static function isSafe(Request $request): bool
    {
        return 'QUERY' === $request->method->value;
    }
}
