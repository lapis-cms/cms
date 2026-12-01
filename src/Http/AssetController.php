<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Assets\AssetMapper;
use Lapis\Paths;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\NotFound;
use Tempest\Http\Responses\Ok;
use Tempest\Router\Get;

use function file_get_contents;
use function is_file;
use function pathinfo;
use function realpath;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strtolower;

use const PATHINFO_EXTENSION;

/**
 * Serves /assets (versioned, through the asset mapper) and /uploads in
 * development. In production run `./lapis assets:compile` and link
 * public/uploads → storage/uploads (`./lapis storage:link`) so the web server
 * handles these without PHP.
 */
final readonly class AssetController
{
    /** Content types by file extension; anything else is application/octet-stream. */
    private const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'mjs' => 'text/javascript; charset=utf-8',
        'json' => 'application/json',
        'map' => 'application/json',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'avif' => 'image/avif',
        'ico' => 'image/x-icon',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'ttf' => 'font/ttf',
        'otf' => 'font/otf',
        'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=utf-8',
        'mp4' => 'video/mp4',
        'webm' => 'video/webm',
    ];

    /** The assets and the site's folders. */
    public function __construct(
        private AssetMapper $assets,
        private Paths $paths,
    ) {}

    /** An asset from assets/ in development (compiled ones are served by the web server); a versioned URL caches for a year. */
    #[Get('/assets/{file:.+}')]
    public function asset(Request $_request, string $file): Response
    {
        $logical = $this->assets->logicalFromUrl("/assets/{$file}");

        if (null === $logical) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        $versioned = $this->assets->url($logical) === "/assets/{$file}";

        return $this->send($this->assets->contents($logical), $logical, $versioned);
    }

    /** An uploaded file (when the web server does not serve uploads/ itself). */
    #[Get('/uploads/{file:.+}')]
    public function upload(Request $_request, string $file): Response
    {
        if (str_contains($file, '..') || str_contains($file, '\\') || str_contains($file, "\0")) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        $root = realpath($this->paths->uploads());
        $path = realpath($this->paths->uploads($file));
        $isFile = false !== $path && is_file($path);

        if (false === $root || false === $path || ! str_starts_with($path, "{$root}/") || ! $isFile) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        return $this->send((string) file_get_contents($path), $path, immutable: true);
    }

    /** The content type of a file by its extension. */
    public static function contentType(string $file): string
    {
        return self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
    }

    // @mago-expect lint:no-boolean-flag-parameter whether the asset is versioned (an immutable cache), decided by its caller.
    /** A file's response: its type, nosniff, and the cache it may live in. */
    private function send(string $contents, string $name, bool $immutable): Response
    {
        $response = new Ok($contents)
            ->addHeader('Content-Type', self::contentType($name))
            ->addHeader('X-Content-Type-Options', 'nosniff')
            ->addHeader('Cache-Control', $immutable ? 'public, max-age=31536000, immutable' : 'no-cache');

        if (str_ends_with(strtolower($name), '.svg')) {
            $response->addHeader('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'");
        }

        return $response;
    }
}
