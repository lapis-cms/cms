<?php

declare(strict_types=1);

namespace Lapis\Http;

use Tempest\Container\Singleton;
use Tempest\Http\Request;
use Tempest\Http\Response;
use WeakReference;

use function array_any;
use function base64_encode;
use function in_array;
use function is_string;
use function random_bytes;
use function str_contains;
use function strtolower;
use function strtr;

/**
 * Per-request cryptographic CSP nonce (128-bit entropy), reset for every
 * request and generated on demand when a CSP policy or template asks for one.
 *
 * @api
 */
#[Singleton]
final class CspNonce
{
    /** Base64-encoded 128-bit nonce for the current request, null until activated. */
    private ?string $value = null;

    /** @var WeakReference<Request>|null the request this nonce belongs to */
    private ?WeakReference $request = null;

    /** Generates (once per request) and returns the base64-encoded 128-bit nonce. */
    public function value(): string
    {
        return $this->value ??= base64_encode(random_bytes(16));
    }

    /**
     * The active nonce for this request, or null when no nonce has been activated.
     *
     * @mutation-free
     */
    public function current(): ?string
    {
        return $this->value;
    }

    /** Ensures a fresh nonce state when entering a request directly without SecurityHeaders. */
    public function beginRequest(Request $request): void
    {
        if ($this->request?->get() === $request) {
            return;
        }

        $this->reset($request);
    }

    /** Clears the nonce for a new request. */
    public function reset(?Request $request = null): void
    {
        $this->value = null;
        $this->request = null === $request ? null : WeakReference::create($request);
    }

    /**
     * Whether a header name is a Content-Security-Policy header (enforced or report-only).
     *
     * @pure
     */
    public static function isCspHeader(string $name): bool
    {
        return in_array(strtolower($name), ['content-security-policy', 'content-security-policy-report-only'], strict: true);
    }

    /**
     * Whether a CSP policy string contains a `'nonce'` or `{nonce}` placeholder.
     *
     * @pure
     */
    public static function usesNonce(string $policy): bool
    {
        return str_contains($policy, '{nonce}') || str_contains($policy, "'nonce'");
    }

    /**
     * Substitutes `'nonce'` and `{nonce}` placeholders in a CSP header with `'nonce-<value>'`.
     *
     * @pure
     */
    public static function applyToPolicy(string $policy, string $nonce): string
    {
        return strtr($policy, [
            "'nonce-{nonce}'" => "'nonce-{$nonce}'",
            "'{nonce}'" => "'nonce-{$nonce}'",
            'nonce-{nonce}' => "nonce-{$nonce}",
            '{nonce}' => "'nonce-{$nonce}'",
            "'nonce'" => "'nonce-{$nonce}'",
        ]);
    }

    /** Replaces any unresolved `'nonce'` / `{nonce}` placeholders on CSP response headers. */
    public function applyToResponse(Response $response): void
    {
        foreach (['Content-Security-Policy', 'Content-Security-Policy-Report-Only'] as $headerName) {
            $header = $response->getHeader($headerName);

            if (null === $header) {
                continue;
            }

            $needsResolution = array_any($header->values, static fn (mixed $value): bool => is_string($value) && self::usesNonce($value));

            if (! $needsResolution) {
                continue;
            }

            $nonce = $this->value();
            $originalName = $header->name;
            $values = $header->values;
            $response->removeHeader($originalName);

            /** @var mixed $value */
            foreach ($values as $value) {
                if (! is_string($value)) {
                    continue;
                }

                $response->addHeader($originalName, self::usesNonce($value) ? self::applyToPolicy($value, $nonce) : $value);
            }
        }
    }
}
