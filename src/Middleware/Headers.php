<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Http\CspNonce;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function Tempest\Container\get;

/**
 * Adds response headers, e.g. the site's own Content-Security-Policy.
 *
 *   return [new Headers(['Content-Security-Policy' => "default-src 'self'"])];
 *   return [new Headers(['Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce'"])];
 */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class Headers implements HttpMiddleware
{
    /** @param array<string, string> $headers */
    public function __construct(
        private array $headers,
        private bool $replace = true,
    ) {}

    /** Adds the headers to the page's response (replacing existing ones by default), resolving CSP nonces. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $cspNonce = get(CspNonce::class);
        $cspNonce->beginRequest($request);

        $usesNonce = $this->usesCspNonce();

        if ($usesNonce) {
            $cspNonce->value();
        }

        $response = $next($request);

        foreach ($this->headers as $name => $value) {
            $existing = $response->getHeader($name);

            if (null !== $existing) {
                if (! $this->replace) {
                    continue;
                }

                $response->removeHeader($existing->name);
            }

            $resolved = CspNonce::isCspHeader($name) && CspNonce::usesNonce($value) ? CspNonce::applyToPolicy($value, $cspNonce->value()) : $value;

            $response->addHeader($name, $resolved);
        }

        return $response;
    }

    /**
     * Whether any configured CSP header asks for a per-request nonce.
     *
     * @mutation-free
     */
    private function usesCspNonce(): bool
    {
        foreach ($this->headers as $name => $value) {
            if (CspNonce::isCspHeader($name) && CspNonce::usesNonce($value)) {
                return true;
            }
        }

        return false;
    }
}
