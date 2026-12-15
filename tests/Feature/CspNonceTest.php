<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Assets\ImportMap;
use Lapis\Forms\ReCaptcha;
use Lapis\Http\CspNonce;
use Lapis\Http\PageCache;
use Lapis\Http\SecurityHeaders;
use Lapis\LapisConfig;
use Lapis\Middleware\Headers;
use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;
use Tempest\Cache\Cache;
use Tempest\Http\GenericRequest;
use Tempest\Http\GenericResponse;
use Tempest\Http\Method;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddlewareCallable;

use function array_unique;
use function base64_decode;
use function expect;
use function file_put_contents;
use function hash;
use function is_dir;
use function mkdir;
use function preg_match;
use function preg_match_all;
use function strlen;

/**
 * Tests per-request CSP nonces across Headers, SecurityHeaders, ImportMap,
 * Cms::nonce(), EditorInjector, FormRenderer, and PageCache.
 */
final class CspNonceTest extends TestCase
{
    /** Writes temporary middleware and pages, so run on a copy of the fixture site. */
    protected bool $copySite = true;

    /** Generates a 128-bit cryptographic nonce lazily once per request and resets cleanly. */
    #[Test]
    public function cspNonceGenerates128BitEntropyOncePerRequestAndResets(): void
    {
        $cspNonce = new CspNonce();

        expect($cspNonce->current())->toBeNull();

        $first = $cspNonce->value();
        $decoded = base64_decode($first, strict: true);

        expect($decoded)
            ->toBeString()
            ->and(strlen((string) $decoded))
            ->toBe(16)
            ->and($cspNonce->current())
            ->toBe($first)
            ->and($cspNonce->value())
            ->toBe($first);

        $cspNonce->reset();
        expect($cspNonce->current())->toBeNull();

        $second = $cspNonce->value();
        expect($second)->not->toBe($first);
    }

    /** Substitutes `'nonce'` and `{nonce}` placeholders cleanly in CSP header policies. */
    #[Test]
    public function securityHeadersSubstitutesAllNoncePlaceholderForms(): void
    {
        $nonce = 'r4nd0mN0nc3==';

        expect(SecurityHeaders::usesNonce("default-src 'self'; script-src 'self' 'nonce'"))
            ->toBeTrue()
            ->and(SecurityHeaders::usesNonce("default-src 'self'; script-src 'self' {nonce}"))
            ->toBeTrue()
            ->and(SecurityHeaders::usesNonce("default-src 'self'"))
            ->toBeFalse()
            ->and(SecurityHeaders::usesNonce("default-src 'self'; script-src 'nonce-fixed=='"))
            ->toBeFalse()
            ->and(SecurityHeaders::cspWithNonce("default-src 'self'; script-src 'self' 'nonce'; style-src 'nonce'", $nonce))
            ->toBe("default-src 'self'; script-src 'self' 'nonce-r4nd0mN0nc3=='; style-src 'nonce-r4nd0mN0nc3=='")
            ->and(SecurityHeaders::cspWithNonce("default-src 'self'; script-src 'self' {nonce}", $nonce))
            ->toBe("default-src 'self'; script-src 'self' 'nonce-r4nd0mN0nc3=='")
            ->and(SecurityHeaders::cspWithNonce("default-src 'self'; script-src 'self' '{nonce}'", $nonce))
            ->toBe("default-src 'self'; script-src 'self' 'nonce-r4nd0mN0nc3=='")
            ->and(SecurityHeaders::cspWithNonce("default-src 'self'; script-src 'self' 'nonce-{nonce}'", $nonce))
            ->toBe("default-src 'self'; script-src 'self' 'nonce-r4nd0mN0nc3=='");
    }

    /** Wires the exact per-request nonce into Content-Security-Policy, <x-importmap />, and $cms->nonce(). */
    #[Test]
    public function wiresPerRequestNonceIntoImportmapTemplateAndHeader(): void
    {
        $this->writeCspPage("default-src 'self'; script-src 'self' 'nonce'; style-src 'self' 'nonce'");

        $first = $this->visit('/csp')->assertOk();
        $firstNonce = $this->extractHeaderNonce($first->response->getHeader('Content-Security-Policy')?->first());
        $firstBody = (string) $first->body;

        expect($firstBody)
            ->toContain("<script type=\"importmap\" nonce=\"{$firstNonce}\">")
            ->toContain("<script type=\"module\" nonce=\"{$firstNonce}\">import \"app\";</script>")
            ->toContain('<link rel="stylesheet" href="/assets/css/app-')
            ->toContain("nonce=\"{$firstNonce}\">")
            ->toContain("<script nonce=\"{$firstNonce}\">window.cspOk = true;</script>");

        // Every request generates a new unique nonce, and sites without CSP keep clean tags.
        $second = $this->visit('/csp')->assertOk();
        $secondNonce = $this->extractHeaderNonce($second->response->getHeader('Content-Security-Policy')?->first());
        expect($secondNonce)->not->toBe($firstNonce);

        $plain = (string) $this->visit('/')->assertOk()->body;
        expect($plain)
            ->toContain('<script type="importmap">')
            ->toContain('<script type="module">import "app";</script>')
            ->not->toContain('nonce=');
    }

    /** Ensures PageCache never serves a stale nonce and always matches the response CSP header. */
    #[Test]
    public function cachedPagesAlwaysReceiveFreshMatchingNoncePerRequest(): void
    {
        $this->writeCspPage("default-src 'self'; script-src 'self' {nonce}; style-src 'self' {nonce}");

        // First request: cache miss, renders and caches the page.
        $miss = $this->visit('/csp')->assertOk();
        $nonce1 = $this->extractHeaderNonce($miss->response->getHeader('Content-Security-Policy')?->first());
        $body1 = (string) $miss->body;

        expect($miss->response->getHeader('X-Lapis-Cache'))
            ->toBeNull()
            ->and($body1)
            ->toContain("<script type=\"importmap\" nonce=\"{$nonce1}\">")
            ->toContain("<script nonce=\"{$nonce1}\">window.cspOk = true;</script>");

        $this->assertCached('csp');

        // Raw cache storage must NOT persist the first visitor's nonce.
        $rawCached = $this->container->get(Cache::class, PageCache::TAG)->get('page.' . hash('xxh128', data: '/csp'));
        expect($rawCached)
            ->toBeArray()
            ->and((string) ($rawCached['html'] ?? ''))
            ->not->toContain($nonce1);

        // Second request: cache hit must issue a fresh nonce matching both header and body.
        $hit1 = $this->visit('/csp')->assertOk();
        $nonce2 = $this->extractHeaderNonce($hit1->response->getHeader('Content-Security-Policy')?->first());
        $body2 = (string) $hit1->body;

        $this->assertHeaderContains($hit1, 'X-Lapis-Cache', 'hit');
        expect($nonce2)
            ->not->toBe($nonce1)->and($body2)
            ->not->toContain($nonce1)->and($body2)->toContain("<script type=\"importmap\" nonce=\"{$nonce2}\">")->and($body2)->toContain(
                "<script type=\"module\" nonce=\"{$nonce2}\">import \"app\";</script>",
            )->and($body2)->toContain("<script nonce=\"{$nonce2}\">window.cspOk = true;</script>");

        // Third request: another cache hit must produce yet another fresh nonce.
        $hit2 = $this->visit('/csp')->assertOk();
        $nonce3 = $this->extractHeaderNonce($hit2->response->getHeader('Content-Security-Policy')?->first());
        $body3 = (string) $hit2->body;

        $this->assertHeaderContains($hit2, 'X-Lapis-Cache', 'hit');
        expect($nonce3)
            ->not->toBe($nonce1)
            ->not->toBe($nonce2)->and($body3)
            ->not->toContain($nonce1)
            ->not->toContain($nonce2)->and($body3)->toContain("<script nonce=\"{$nonce3}\">window.cspOk = true;</script>");
    }

    /** Adds the request nonce to the injected editor stylesheet and module script without altering lapis-state. */
    #[Test]
    public function editorInjectorAppliesActiveNonceToScriptAndStylesheet(): void
    {
        $this->writeCspPage("default-src 'self'; script-src 'self' 'nonce'; style-src 'self' 'nonce'");
        $this->actingAsEditor();

        $response = $this->visit('/csp')->assertOk();
        $nonce = $this->extractHeaderNonce($response->response->getHeader('Content-Security-Policy')?->first());
        $body = (string) $response->body;

        $this->assertSeeEditor($response);
        expect($body)
            ->toContain("page.css\" nonce=\"{$nonce}\">")
            ->toContain("editor.js\" nonce=\"{$nonce}\"></script>")
            ->toContain('<script type="application/json" id="lapis-state">');

        expect($this->editorState('/csp'))->toHaveKey('prefix', '/_lapis');
    }

    /** Automatically attaches the active nonce to captcha scripts inside <x-form>. */
    #[Test]
    public function formRendererAppliesActiveNonceToCaptchaScripts(): void
    {
        $this->container->get(LapisConfig::class)->captcha = new ReCaptcha('site-key', 'secret-key', version: 3);
        $this->writeCspPage(
            "default-src 'self'; script-src 'self' 'nonce'",
            "<x-layout>\n    <x-form name=\"contact\" />\n</x-layout>\n",
        );

        $response = $this->visit('/csp')->assertOk();
        $nonce = $this->extractHeaderNonce($response->response->getHeader('Content-Security-Policy')?->first());
        $body = (string) $response->body;

        expect($body)
            ->toContain("<script nonce=\"{$nonce}\" src=\"https://www.google.com/recaptcha/api.js?render=site-key\" async defer></script>")
            ->toContain("<script nonce=\"{$nonce}\">(() => {");
    }

    /** Supports Report-Only policies, nested Headers middleware, and explicit :nonce attribute. */
    #[Test]
    public function supportsReportOnlyNestedHeadersAndExplicitAttribute(): void
    {
        $dir = $this->paths->pages('csp-report');
        is_dir($dir) || mkdir($dir, permissions: 0o775, recursive: true);
        file_put_contents(
            "{$dir}/_middleware.php",
            <<<'PHP'
            <?php

            use Lapis\Middleware\Headers;

            return [
                new Headers(['X-Outer' => 'yes']),
                new Headers(['Content-Security-Policy-Report-Only' => "default-src 'self'; script-src {nonce}"]),
            ];
            PHP,
        );
        file_put_contents(
            "{$dir}/index.php",
            data: "<x-layout>\n    <p data-nonce=\"<?= \$cms->nonce() ?>\">Report</p>\n</x-layout>\n",
        );

        $response = $this->visit('/csp-report')->assertOk();
        $this->assertHeaderContains($response, 'X-Outer', 'yes');

        $nonce = $this->extractHeaderNonce($response->response->getHeader('Content-Security-Policy-Report-Only')?->first());
        $body = (string) $response->body;

        expect($body)
            ->toContain("<script type=\"importmap\" nonce=\"{$nonce}\">")
            ->toContain("data-nonce=\"{$nonce}\"");

        // Direct isolated Headers middleware invocations across two requests get distinct nonces.
        $headers = new Headers(['Content-Security-Policy' => "script-src 'nonce'"]);
        $next = new HttpMiddlewareCallable(static fn (): GenericResponse => new GenericResponse(Status::OK, 'ok'));
        $resA = $headers(new GenericRequest(Method::GET, '/a'), $next);
        $resB = $headers(new GenericRequest(Method::GET, '/b'), $next);

        $nonceA = $this->extractHeaderNonce($resA->getHeader('Content-Security-Policy')?->first());
        $nonceB = $this->extractHeaderNonce($resB->getHeader('Content-Security-Policy')?->first());
        expect($nonceA)->not->toBe($nonceB);

        // ImportMap::render() also honors an explicit nonce passed directly.
        $rendered = $this->container->get(ImportMap::class)->render(['app'], 'explicit-nonce');
        expect($rendered)
            ->toContain('<script type="importmap" nonce="explicit-nonce">')
            ->toContain('<script type="module" nonce="explicit-nonce">');
    }

    /** Writes a temporary /csp page and its _middleware.php on the copied fixture site. */
    private function writeCspPage(string $csp, ?string $template = null): void
    {
        $dir = $this->paths->pages('csp');
        is_dir($dir) || mkdir($dir, permissions: 0o775, recursive: true);

        file_put_contents(
            "{$dir}/_middleware.php",
            <<<PHP
            <?php

            use Lapis\Middleware\Headers;

            return [
                new Headers(['Content-Security-Policy' => "{$csp}"]),
            ];
            PHP,
        );

        file_put_contents(
            "{$dir}/index.php",
            $template ?? "<x-layout>\n    <h1>CSP</h1>\n    <script nonce=\"{{ \$cms->nonce() }}\">window.cspOk = true;</script>\n</x-layout>\n",
        );
    }

    /** Extracts and validates the base64 128-bit nonce token from a Content-Security-Policy header. */
    private function extractHeaderNonce(mixed $header): string
    {
        expect($header)->toBeString();

        $matches = [];
        $matched = preg_match("/'nonce-([A-Za-z0-9+\/=]+)'/", (string) $header, $matches);
        expect($matched)->toBe(1);

        $nonce = $matches[1] ?? '';
        $decoded = base64_decode($nonce, strict: true);
        expect($decoded)
            ->toBeString()
            ->and(strlen((string) $decoded))
            ->toBe(16);

        // If multiple directives share the nonce, they must all use the exact same value.
        $all = [];
        preg_match_all("/'nonce-([A-Za-z0-9+\/=]+)'/", (string) $header, $all);
        expect(array_unique($all[1] ?? []))->toBe([$nonce]);

        return $nonce;
    }
}
