<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Content\Preview;
use Lapis\Content\ScheduledPublishing;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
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

use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function arsort;
use function explode;
use function implode;
use function in_array;
use function is_numeric;
use function is_string;
use function parse_url;
use function preg_match;
use function str_ends_with;
use function strtolower;
use function trim;

use const PHP_URL_QUERY;

/**
 * The catch-all routes: every request a page file answers. GET is served from
 * the page cache when it can be; other methods pass the cross-site check
 * (#[CrossSite], #[ApiKey] and Cors origins aside). PageRenderer renders,
 * PageResponder calls the page's functions.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect the catch-all page route: cache, preview, cross-site and method checks before the responder.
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
        private LocaleContext $locales,
        private LapisConfig $config,
    ) {}

    /**
     * The home page.
     *
     * @throws InvalidArgumentException never: the prefix is one of the configured languages
     */
    #[Get('/')]
    public function home(Request $request): Response
    {
        return $this->show($request, '');
    }

    /**
     * A page, from the page cache when it may be. The path's language prefix (/en/about) picks the content language.
     *
     * @throws InvalidArgumentException never: the prefix is one of the configured languages
     */
    #[Get('/{path:.+}')]
    public function show(Request $request, string $path): Response
    {
        $this->cacheRules->reset();

        // Hosts without cron: due scheduled publishing runs before the page cache is read.
        $this->schedules->runIfDue();

        ['locale' => $locale, 'path' => $innerPath, 'prefixed' => $prefixed] = $this->locales->stripPrefix($path);
        $redirect = $this->localeRedirect($request, $locale, $innerPath, $prefixed);

        if (null !== $redirect) {
            return $redirect;
        }

        if ($this->locales->isMultilingual()) {
            $this->locales->switch($locale);
        }

        // A preview link shows the drafts: activated before the page renders.
        /** @var mixed $token */
        $token = $request->query['preview'] ?? null;
        $previewing = $this->preview->activate(is_string($token) ? $token : null, $innerPath);
        /** @var mixed $rawEditorPreview */
        $rawEditorPreview = $request->query['_lapis_preview'] ?? null;
        $editorPreview = $this->auth->check() && in_array($rawEditorPreview, ['1', 1, 'true', true], strict: true);

        if ($editorPreview) {
            $this->preview->suppressEditor();
        }

        $response = $this->middleware->run(
            $request,
            $innerPath,
            fn (Request $request): Response => $this->page($request, $path, $innerPath),
        );

        return $previewing || $editorPreview
            ? $response->addHeader('X-Robots-Tag', 'noindex, nofollow')->addHeader('Cache-Control', 'private, no-store')
            : $response;
    }

    // Other methods go to the functions in the page files (#[Post] …). Lapis checks
    // cross-site requests itself, per function: #[CrossSite] lets webhooks in.
    /**
     * A non-GET request to the home page (see action()).
     *
     * @throws InvalidArgumentException never: the prefix is one of the configured languages
     */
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

    /**
     * A non-GET request: the handler its page or route file has for the method.
     *
     * @throws InvalidArgumentException never: the prefix is one of the configured languages
     */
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

        ['locale' => $locale, 'path' => $innerPath] = $this->locales->stripPrefix($path);
        if ($this->locales->isMultilingual()) {
            $this->locales->switch($locale);
        }
        $this->preview->activate(null, $innerPath);

        return $this->middleware->run($request, $innerPath, function (Request $request) use ($innerPath, $path): Response {
            $resolved = $this->router->resolve($innerPath);

            if (null === $resolved) {
                return $this->pages->notFound($request, $innerPath, loggedPath: $path);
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

    /**
     * Where a GET goes before a page is looked for, null for none: the default language's
     * prefix is dropped (301), and the bare home of a site that prefixes every language
     * goes to the visitor's best language (302).
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the URL had a language prefix, as stripPrefix() reports it.
    private function localeRedirect(Request $request, string $locale, string $innerPath, bool $prefixed): ?Redirect
    {
        if (! $this->locales->isMultilingual() || 'GET' !== $request->method->value) {
            return null;
        }

        $query = (string) parse_url($request->uri, PHP_URL_QUERY);
        $suffix = '' === $query ? '' : "?{$query}";

        if ($prefixed && $locale === $this->config->locale && ! $this->config->prefixDefaultLocale) {
            return new Redirect("/{$innerPath}{$suffix}", permanent: true);
        }

        if ($prefixed || '' !== $innerPath || ! $this->config->prefixDefaultLocale) {
            return null;
        }

        $accepted = (string) $request->headers->get('accept-language');

        $negotiated = $this->negotiate($accepted);

        return new Redirect("/{$negotiated}{$suffix}", permanent: false)->addHeader('Vary', 'Accept-Language');
    }

    /** The first active language of an Accept-Language header (by quality, then order; "pt-BR" also matches "pt"), else the default. */
    private function negotiate(string $header): string
    {
        $active = array_keys($this->locales->locales());
        /** @var array<string, float> $weights code => quality, the first mention of a code counts */
        $weights = [];

        foreach (explode(',', $header) as $part) {
            $pieces = explode(';', trim($part));
            $code = strtolower(trim($pieces[0]));
            $found = [];
            $hasQuality = 1 === preg_match('/q=([0-9.]+)/', $pieces[1] ?? '', $found);
            $raw = $found[1] ?? '1';
            $quality = $hasQuality && is_numeric($raw) ? (float) $raw : 1.0;

            if ('' === $code || $quality <= 0 || array_key_exists($code, $weights)) {
                continue;
            }

            $weights[$code] = $quality;
        }

        // arsort is stable: equal qualities keep the header's order.
        arsort($weights);

        foreach (array_keys($weights) as $code) {
            foreach ([$code, explode('-', $code)[0]] as $candidate) {
                if (in_array($candidate, $active, strict: true)) {
                    return $candidate;
                }
            }
        }

        return $this->config->locale;
    }

    /**
     * Renders a page, caching it when it may be.
     *
     * @param string $path the request path, with its language prefix: the page cache's key and the canonical redirect's target
     * @param string $innerPath the path without the prefix, which the router resolves
     */
    private function page(Request $request, string $path, string $innerPath): Response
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

        $resolved = $this->router->resolve($innerPath);

        if (null === $resolved) {
            return $this->pages->notFound($request, $innerPath, loggedPath: $path);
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
            $this->cache->put($path, $body, $this->cacheRules->ttl, array_keys($this->cacheRules->tags));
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
