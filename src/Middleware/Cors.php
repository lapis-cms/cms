<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Http\CrossOrigin;
use Lapis\SiteCodeWasInvalid;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function implode;
use function in_array;
use function preg_match;
use function preg_quote;
use function rtrim;
use function str_contains;
use function strtolower;
use function strtoupper;
use function strval;
use function Tempest\Container\get;

/**
 * Lets pages and page functions be called from other origins (fetch() on
 * another site, a separate front end). Answers the browser's preflight
 * (OPTIONS) itself and adds the Access-Control-* headers to the response.
 *
 *   'api/*' => new Cors(origins: ['https://app.example.com']),
 *   'api/*' => new Cors(origins: ['https://*.example.com'], methods: ['GET', 'POST'], credentials: true),
 *   'feed' => new Cors(origins: ['*']),                          // public, read-only
 *
 * A listed origin also passes Lapis's cross-site check for the given
 * methods, so its POST reaches the #[Post] function without #[CrossSite].
 * `*` does not: anyone could send it, so a public write endpoint still
 * needs #[CrossSite] or #[ApiKey].
 */
#[SkipDiscovery]
// @mago-expect lint:cyclomatic-complexity,kan-defect a CORS policy: origins, methods, headers, credentials and Vary, as the specification lists them.
final readonly class Cors implements HttpMiddleware
{
    /** @var list<string> */
    private array $methods;

    /**
     * @param list<string> $origins exact origins (`https://app.example.com`), `https://*.example.com` for subdomains, or `*`
     * @param list<string> $methods methods other origins may use
     * @param list<string> $headers request headers they may send
     * @param list<string> $expose response headers their scripts may read
     * @param bool $credentials allow cookies and HTTP auth (not with `*`)
     * @param int $maxAge seconds the browser may remember a preflight
     *
     * No origin, or credentials for every origin, is a bug in the site's code (SiteCodeWasInvalid).
     */
    // @mago-expect lint:excessive-parameter-list the policy's options, set by name in lapis.config.php.
    public function __construct(
        private array $origins,
        array $methods = ['GET', 'HEAD', 'POST', 'QUERY'],
        private array $headers = ['Content-Type', 'Accept', 'Authorization', 'X-Api-Key', 'X-Requested-With'],
        private array $expose = [],
        private bool $credentials = false,
        private int $maxAge = 600,
    ) {
        if ([] === $origins) {
            throw new SiteCodeWasInvalid('Cors needs at least one origin.');
        }

        if ($credentials && in_array('*', $origins, strict: true)) {
            throw new SiteCodeWasInvalid('Cors: credentials cannot be allowed for every origin (*); list the origins.');
        }

        foreach ($origins as $origin) {
            $invalid = '*' !== $origin && ! preg_match('#^https?://(\*\.)?[a-z0-9.-]+(:\d+)?$#i', $origin);

            if ($invalid) {
                throw new SiteCodeWasInvalid("Cors: \"{$origin}\" is not an origin (scheme://host[:port], no path).");
            }
        }

        $this->methods = array_values(array_unique(array_map('strtoupper', $methods)));
    }

    /** Answers a preflight, and adds the CORS headers of an allowed origin to the response. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $origin = $request->headers->get('origin');
        $allowed = null === $origin ? null : $this->allowOrigin($origin);
        $method = $request->method->value;

        // Preflight: answered here, the page is not run.
        $preflight = 'OPTIONS' === $method && null !== $origin && $request->headers->get('access-control-request-method') !== null;

        if ($preflight) {
            $requested = strtoupper((string) $request->headers->get('access-control-request-method'));

            if (null === $allowed || ! in_array($requested, $this->methods, strict: true)) {
                return $this->vary(new GenericResponse(Status::NO_CONTENT, ''));
            }

            $response = new GenericResponse(Status::NO_CONTENT, '', [
                'Access-Control-Allow-Origin' => $allowed,
                'Access-Control-Allow-Methods' => implode(', ', $this->methods),
                'Access-Control-Max-Age' => (string) $this->maxAge,
            ]);

            $requestedHeaders = $this->requestedHeaders((string) $request->headers->get('access-control-request-headers'));

            if ([] !== $requestedHeaders) {
                $response->addHeader('Access-Control-Allow-Headers', implode(', ', $requestedHeaders));
            }

            return $this->vary($this->withCredentials($response));
        }

        // A listed origin (not `*`) counts as the site's own for the cross-site check.
        if (null !== $origin && null !== $allowed && '*' !== $allowed && in_array($method, $this->methods, strict: true)) {
            get(CrossOrigin::class)->trust($origin);
        }

        $response = $next($request);

        if (null !== $allowed && in_array('HEAD' === $method ? 'GET' : $method, [...$this->methods, 'OPTIONS'], strict: true)) {
            self::replace($response, 'Access-Control-Allow-Origin', $allowed);

            if ([] !== $this->expose) {
                self::replace($response, 'Access-Control-Expose-Headers', implode(', ', $this->expose));
            }

            $this->withCredentials($response);
        }

        return $this->vary($response);
    }

    /** The value for Access-Control-Allow-Origin, or null when the origin is not allowed. */
    private function allowOrigin(string $origin): ?string
    {
        $origin = strtolower(rtrim($origin, characters: '/'));

        foreach ($this->origins as $pattern) {
            $pattern = strtolower($pattern);

            if ('*' === $pattern) {
                // With credentials the browser wants the exact origin, but `*` excludes credentials.
                return '*';
            }

            if ($pattern === $origin) {
                return $origin;
            }

            // https://*.example.com: one or more subdomain labels, same scheme and port.
            if (str_contains($pattern, '://*.')) {
                [$scheme, $rest] = explode('://*.', $pattern, limit: 2) + [1 => ''];

                $matched = 1 === preg_match('#^' . preg_quote($scheme, delimiter: '#') . '://([a-z0-9-]+\.)+' . preg_quote($rest, delimiter: '#') . '$#', $origin);

                if ($matched) {
                    return $origin;
                }
            }
        }

        return null;
    }

    /** @return list<string> the requested headers that are allowed */
    private function requestedHeaders(string $header): array
    {
        $allowed = array_map(strtolower(...), $this->headers);
        $requested = array_filter(array_map(trim(...), explode(',', $header)), static fn (string $h): bool => '' !== $h);

        return array_values(array_filter($requested, static fn (string $h): bool => in_array(strtolower($h), $allowed, strict: true)));
    }

    /** Adds Allow-Credentials when the policy allows them. */
    private function withCredentials(Response $response): Response
    {
        if ($this->credentials) {
            self::replace($response, 'Access-Control-Allow-Credentials', 'true');
        }

        return $response;
    }

    /** The answer depends on the Origin header (unless it is `*` for everyone): shared caches must know. */
    private function vary(Response $response): Response
    {
        if (['*'] === $this->origins) {
            return $response;
        }

        $vary = $response->getHeader('Vary');
        $values = null === $vary ? [] : array_map(trim(...), explode(',', implode(',', array_map(strval(...), $vary->values))));

        $varies = in_array('origin', array_map(strtolower(...), $values), strict: true);

        if (! $varies) {
            $response->addHeader('Vary', 'Origin');
        }

        return $response;
    }

    /** Sets a header, replacing what was there. */
    private static function replace(Response $response, string $name, string $value): void
    {
        $existing = $response->getHeader($name);

        if (null !== $existing) {
            $response->removeHeader($existing->name);
        }

        $response->addHeader($name, $value);
    }
}
