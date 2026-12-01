<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\LapisConfig;
use Lapis\Seo\IndexNow;
use Lapis\Seo\Seo;
use Lapis\Seo\Sitemap;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\NotFound;
use Tempest\Http\Responses\Ok;
use Tempest\Router\Get;

use function array_map;
use function explode;
use function htmlspecialchars;
use function implode;
use function preg_replace;
use function Tempest\env;

use const ENT_XML1;

final readonly class SeoController
{
    /** The sitemap, the page SEO, the config (robots rules) and IndexNow. */
    public function __construct(
        private Sitemap $sitemap,
        private Seo $seo,
        private LapisConfig $config,
        private IndexNow $indexNow,
    ) {}

    /** sitemap.xml: the pages search engines may list. */
    #[Get('/sitemap.xml')]
    public function sitemap(Request $request): Response
    {
        $base = $this->base($request);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($this->sitemap->entries() as $entry) {
            $loc = htmlspecialchars($base . '/' . implode('/', array_map('rawurlencode', '' === $entry['path'] ? [] : explode('/', $entry['path']))), ENT_XML1);
            $xml .= "  <url><loc>{$loc}</loc>" . ($entry['lastmod'] ? "<lastmod>{$entry['lastmod']}</lastmod>" : '') . "</url>\n";
        }

        $hasBase = '' !== $this->seo->base();
        $cacheControl = $hasBase ? 'public, max-age=3600' : 'private, no-store';

        return new Ok("{$xml}</urlset>\n")
            ->addHeader('Content-Type', 'application/xml; charset=utf-8')
            ->addHeader('Cache-Control', $cacheControl);
    }

    /** robots.txt; a copy outside production disallows everything. */
    #[Get('/robots.txt')]
    public function robots(Request $request): Response
    {
        // A staging or local copy must never end up in search results.
        $environment = (string) env('ENVIRONMENT', default: 'local');
        $lines = 'production' === $environment
            ? ['User-agent: *', 'Disallow: /_lapis/', ...$this->config->robots, '', "Sitemap: {$this->base($request)}/sitemap.xml"]
            : ['User-agent: *', 'Disallow: /'];
        $hasBase = '' !== $this->seo->base();
        $cacheControl = 'production' !== $environment || $hasBase ? 'public, max-age=3600' : 'private, no-store';

        return new Ok(implode("\n", $lines) . "\n")
            ->addHeader('Content-Type', 'text/plain; charset=utf-8')
            ->addHeader('Cache-Control', $cacheControl);
    }

    /** The IndexNow key file (its URL is sent as keyLocation). */
    #[Get('/_lapis/indexnow-key.txt')]
    public function indexNowKey(): Response
    {
        $enabled = $this->indexNow->enabled();

        if (! $enabled) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        return new Ok($this->indexNow->key())->addHeader('Content-Type', 'text/plain; charset=utf-8');
    }

    /** Sitemaps need absolute URLs: BASE_URI, or this request's origin when it is not set. */
    private function base(Request $request): string
    {
        $base = $this->seo->base();

        if ('' !== $base) {
            return $base;
        }

        $host = (string) preg_replace('/[^a-z0-9.:\-\[\]]/i', replacement: '', subject: (string) $request->headers->get('host'));
        $https = ($_SERVER['HTTPS'] ?? '') === 'on' || $request->headers->get('x-forwarded-proto') === 'https';

        return ($https ? 'https://' : 'http://') . ('' === $host ? 'localhost' : $host);
    }
}
