<?php

declare(strict_types=1);

namespace Lapis\Assets;

use FilesystemIterator;
use Lapis\Paths;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tempest\Container\Singleton;

use function array_pop;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function hash;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function rawurldecode;
use function sort;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strrpos;
use function substr;
use function Tempest\Support\Filesystem\create_directory;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function Tempest\Support\Filesystem\delete_directory;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Maps files in /assets to versioned public URLs, Symfony AssetMapper style.
 *
 *   assets/css/app.css  →  /assets/css/app-3f9a1c2e.css
 *
 * In development the files are served through PHP (see AssetController).
 * `./lapis assets:compile` writes them to public/assets together with a
 * manifest, after which the web server serves them directly.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods one asset pipeline (logical path, digest, CSS url() rewriting, manifest, compile): the parts share its memo and manifest.
final class AssetMapper
{
    /** The URL folder assets are served from. */
    public const string PREFIX = '/assets/';

    /** @var array<string, string>|null logical path => public url */
    private ?array $manifest = null;

    /** @var array<string, string> */
    private array $memo = [];

    /** The site's folders. */
    public function __construct(
        private readonly Paths $paths,
    ) {}

    /** The public URL of an asset: from the manifest once compiled, else versioned by its content. */
    public function url(string $logical): string
    {
        $logical = ltrim($logical, characters: '/');

        if (str_starts_with($logical, 'assets/')) {
            $logical = substr($logical, offset: 7);
        }

        $manifest = $this->manifest();

        if ([] !== $manifest) {
            return $manifest[$logical] ?? self::PREFIX . $logical;
        }

        return $this->memo[$logical] ??= $this->versioned($logical);
    }

    /** Whether the asset is a file in assets/. */
    public function exists(string $logical): bool
    {
        return is_file($this->paths->assets($logical));
    }

    /** The first 8 hex digits of the asset's content hash, '' for a missing file. */
    public function digest(string $logical): string
    {
        $file = $this->paths->assets($logical);

        $exists = is_file($file);

        return $exists ? substr(hash('xxh128', $this->contents($logical)), offset: 0, length: 8) : '';
    }

    /** /assets/name-digest.ext, or the plain URL of a missing file. */
    private function versioned(string $logical): string
    {
        $digest = $this->digest($logical);

        if ('' === $digest) {
            return self::PREFIX . $logical;
        }

        $dot = strrpos($logical, needle: '.');
        $slash = strrpos($logical, needle: '/');

        if (false === $dot || false !== $slash && $dot < $slash) {
            return self::PREFIX . "{$logical}-{$digest}";
        }

        return self::PREFIX . substr($logical, offset: 0, length: $dot) . "-{$digest}" . substr($logical, $dot);
    }

    /**
     * Turns `/assets/css/app-3f9a1c2e.css` back into `css/app.css`.
     */
    public function logicalFromUrl(string $url): ?string
    {
        if (! str_starts_with($url, self::PREFIX)) {
            return null;
        }

        $path = rawurldecode(substr($url, strlen(self::PREFIX)));

        if (str_contains($path, '..') || str_contains($path, "\0")) {
            return null;
        }

        $logical = preg_replace('/-[a-f0-9]{8}(\.[^.\/]+)?$/', replacement: '$1', subject: $path);

        $exists = is_file($this->paths->assets($logical));

        return $exists ? $logical : null;
    }

    /** File contents after processing (CSS url() references are versioned). */
    public function contents(string $logical): string
    {
        $contents = (string) file_get_contents($this->paths->assets($logical));

        if (str_ends_with($logical, '.css')) {
            $contents = $this->rewriteCssUrls($logical, $contents);
        }

        return $contents;
    }

    /** Points the relative url()s of a stylesheet at the versioned URLs of the files they name. */
    private function rewriteCssUrls(string $logical, string $css): string
    {
        $dir = dirname($logical);

        return preg_replace_callback(
            '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
            /** @param array<array-key, string> $m */
            function (array $m) use ($dir): string {
                $ref = $m[2] ?? '';

                $matched = 1 === preg_match('#^(data:|https?:|//|/|\#)#i', $ref);

                if ($matched) {
                    return $m[0] ?? '';
                }

                $cut = strcspn($ref, characters: '?#');
                $path = substr($ref, offset: 0, length: $cut);
                $suffix = substr($ref, offset: $cut);
                $target = self::normalize(('.' === $dir ? '' : "{$dir}/") . $path);

                $missing = null === $target || ! is_file($this->paths->assets($target));

                if ($missing) {
                    return $m[0] ?? '';
                }

                return "url(\"{$this->url($target)}{$suffix}\")";
            },
            $css,
        ) ?? $css;
    }

    /** A path with . and .. resolved, null if it climbs out of assets/. */
    public static function normalize(string $path): ?string
    {
        $out = [];

        foreach (explode('/', $path) as $part) {
            if ('' === $part || '.' === $part) {
                continue;
            }

            if ('..' === $part) {
                if ([] === $out) {
                    return null;
                }

                array_pop($out);
                continue;
            }

            $out[] = $part;
        }

        return implode('/', $out);
    }

    /** @return list<string> logical paths of all files in /assets */
    public function all(): array
    {
        $root = $this->paths->assets();

        $isDir = is_dir($root);

        if (! $isDir) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $isFile = $file->isFile();
            $name = $file->getFilename();
            $skip = ! $isFile || str_starts_with($name, '.');

            if ($skip) {
                continue;
            }

            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }

        sort($files);

        return $files;
    }

    /** @return array<string, string> */
    private function manifest(): array
    {
        if (null === $this->manifest) {
            $file = $this->paths->public('assets/manifest.json');
            $exists = is_file($file);
            /** @var mixed $decoded */
            $decoded = $exists ? json_decode((string) file_get_contents($file), associative: true) : [];
            /** @var array<string, string> $manifest written by compile() */
            $manifest = is_array($decoded) ? $decoded : [];
            $this->manifest = $manifest;
        }

        return $this->manifest;
    }

    /** @return array<string, string> written manifest */
    public function compile(): array
    {
        $target = $this->paths->public('assets');
        $this->clearCompiled();
        $this->manifest = [];
        $this->memo = [];

        $manifest = [];

        foreach ($this->all() as $logical) {
            $url = $this->versioned($logical);
            $file = $this->paths->public(ltrim($url, characters: '/'));

            create_directory_for_file($file, permissions: 0o775);

            file_put_contents($file, $this->contents($logical));
            $manifest[$logical] = $url;
        }

        create_directory($target, permissions: 0o775);

        file_put_contents("{$target}/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->manifest = $manifest;

        return $manifest;
    }

    /** Removes public/assets: assets are served from assets/ again. */
    public function clearCompiled(): void
    {
        $target = $this->paths->public('assets');

        $isDir = is_dir($target);

        if (! $isDir) {
            return;
        }

        delete_directory($target);
        $this->manifest = null;
    }
}
