<?php

declare(strict_types=1);

namespace Lapis\Assets;

use Lapis\Paths;
use Tempest\Container\Singleton;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function dirname;
use function file_get_contents;
use function file_put_contents;
use function htmlspecialchars;
use function implode;
use function in_array;
use function is_file;
use function json_encode;
use function preg_match_all;
use function preg_replace;
use function str_ends_with;
use function str_starts_with;
use function strlen;
use function substr;
use function var_export;

use const JSON_HEX_TAG;
use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;

/**
 * Reads `importmap.php` from the project root and renders the import map.
 *
 *   return [
 *       'app'       => ['path' => 'js/app.js', 'entrypoint' => true],
 *       'app.css'   => ['path' => 'css/app.css', 'type' => 'css'],
 *       'lit'       => ['version' => '3.2.1'],          // assets/vendor/lit.js
 *       'swiper.css'=> ['version' => '11.1.0', 'package' => 'swiper', 'file' => 'swiper-bundle.min.css', 'type' => 'css'],
 *   ];
 *
 * Paths are relative to /assets. Remote packages are downloaded to
 * assets/vendor by `./lapis importmap:require <package>`; nothing is loaded
 * from a CDN at runtime.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect reads, resolves and renders importmap.php; resolving the import graph is the bulk of it, kept beside the file format it walks.
final class ImportMap
{
    /** @var null|array<string, array{path: string, type: string, entrypoint: bool, version: ?string, package: ?string, file: ?string}> */
    private ?array $entries = null;

    /** The site's folders and the assets. */
    public function __construct(
        private readonly Paths $paths,
        private readonly AssetMapper $assets,
    ) {}

    /** @return array<string, array{path: string, type: string, entrypoint: bool, version: ?string, package: ?string, file: ?string}> */
    public function entries(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }

        $entries = [];

        foreach ($this->raw() as $name => $entry) {
            $type = $entry['type'] ?? (str_ends_with($entry['path'] ?? $name, '.css') ? 'css' : 'js');

            $entries[$name] = [
                'path' => $entry['path'] ?? self::vendorPath($name, $type),
                'type' => $type,
                'entrypoint' => $entry['entrypoint'] ?? false,
                'version' => $entry['version'] ?? null,
                'package' => $entry['package'] ?? null,
                'file' => $entry['file'] ?? null,
            ];
        }

        return $this->entries = $entries;
    }

    /**
     * Where a downloaded package is kept under assets/: vendor/<name>.js or .css.
     *
     * @pure
     */
    public static function vendorPath(string $name, string $type = 'js'): string
    {
        $name = preg_replace('/\.(js|css)$/', replacement: '', subject: $name);

        return "vendor/{$name}.{$type}";
    }

    /** @return array<string, string> */
    public function imports(): array
    {
        $imports = [];

        foreach ($this->entries() as $name => $entry) {
            if ('js' !== $entry['type']) {
                continue;
            }

            $imports[$name] = $this->assets->url($entry['path']);
        }

        // Remap every local module URL to its versioned URL so that relative
        // imports (`import './menu.js'`) keep working with hashed file names.
        foreach ($this->assets->all() as $logical) {
            if (! (str_ends_with($logical, '.js') || str_ends_with($logical, '.mjs'))) {
                continue;
            }

            $imports[AssetMapper::PREFIX . $logical] = $this->assets->url($logical);
        }

        return $imports;
    }

    /**
     * @param list<string> $entrypoints
     */
    public function render(array $entrypoints = ['app'], ?string $nonce = null): string
    {
        $entries = $this->entries();
        $nonceAttr = null !== $nonce && '' !== $nonce ? ' nonce="' . htmlspecialchars($nonce) . '"' : '';
        $html = [];

        foreach ($entries as $name => $entry) {
            if (! ('css' === $entry['type'] && (in_array($name, $entrypoints, strict: true) || ! $entry['entrypoint']))) {
                continue;
            }

            $html[] = '<link rel="stylesheet" href="' . htmlspecialchars($this->assets->url($entry['path'])) . "\"{$nonceAttr}>";
        }

        $json = json_encode(['imports' => (object) $this->imports()], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_HEX_TAG);
        $html[] = "<script type=\"importmap\"{$nonceAttr}>\n{$json}\n</script>";

        /** @var array<string, true> $preloads */
        $preloads = [];

        foreach ($entrypoints as $name) {
            $entry = $entries[$name] ?? null;

            if (null === $entry || 'js' !== $entry['type']) {
                continue;
            }

            $this->collectPreloads($entry['path'], $preloads);
        }

        foreach (array_keys($preloads) as $logical) {
            $html[] = '<link rel="modulepreload" href="' . htmlspecialchars($this->assets->url($logical)) . "\"{$nonceAttr}>";
        }

        $modules = array_filter($entrypoints, static fn (string $n): bool => ($entries[$n]['type'] ?? null) === 'js');

        if ([] !== $modules) {
            $html[] =
                "<script type=\"module\"{$nonceAttr}>"
                . implode('', array_map(
                    static fn (string $n): string => 'import ' . (string) json_encode($n, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ';',
                    $modules,
                ))
                . '</script>';
        }

        return implode("\n", $html);
    }

    /**
     * Follows static imports so the browser can fetch the whole graph in parallel.
     *
     * @param array<string, true> $seen
     */
    private function collectPreloads(string $logical, array &$seen): void
    {
        $skip = array_key_exists($logical, $seen) || ! $this->assets->exists($logical);

        if ($skip) {
            return;
        }

        $seen[$logical] = true;
        $source = (string) file_get_contents($this->paths->assets($logical));

        $matches = [];
        preg_match_all('/(?:^|[;\s}])import\s*(?:[\w*{}\s,$]+\s*from\s*)?[\'"]([^\'"]+)[\'"]/m', $source, $matches);

        foreach ($matches[1] ?? [] as $specifier) {
            $target = $this->resolveSpecifier($specifier, $logical);

            if (null !== $target) {
                $this->collectPreloads($target, $seen);
            }
        }
    }

    /** The logical path an import of $from means: a relative path or an import map entry, null for another. */
    private function resolveSpecifier(string $specifier, string $from): ?string
    {
        if (str_starts_with($specifier, './') || str_starts_with($specifier, '../')) {
            $dir = dirname($from);

            return AssetMapper::normalize(('.' === $dir ? '' : "{$dir}/") . $specifier);
        }

        if (str_starts_with($specifier, AssetMapper::PREFIX)) {
            return substr($specifier, strlen(AssetMapper::PREFIX));
        }

        $entry = $this->entries()[$specifier] ?? null;

        return $entry && 'js' === $entry['type'] ? $entry['path'] : null;
    }

    /**
     * Persists entries back to importmap.php.
     *
     * @param array<string, array<string, null|bool|string>> $entries
     */
    public function write(array $entries): void
    {
        $lines = [
            '<?php',
            '',
            'declare(strict_types=1);',
            '',
            '/**',
            ' * Import map: bare module names → files in /assets.',
            ' * Manage remote packages with `./lapis importmap:require <name>`.',
            ' */',
            'return [',
        ];

        foreach ($entries as $name => $entry) {
            $parts = [];

            foreach ($entry as $key => $value) {
                if (null === $value || false === $value || 'type' === $key && 'js' === $value) {
                    continue;
                }

                if ('path' === $key && null !== ($entry['version'] ?? null) && $value === self::vendorPath($name, (string) ($entry['type'] ?? 'js'))) {
                    continue;
                }

                $parts[] = var_export($key, return: true) . ' => ' . var_export($value, return: true);
            }

            $lines[] = '    ' . var_export($name, return: true) . ' => [' . implode(', ', $parts) . '],';
        }

        $lines[] = '];';
        file_put_contents($this->paths->root('importmap.php'), implode("\n", $lines) . "\n");
        $this->entries = null;
    }

    /**
     * Raw entries as they are written in importmap.php.
     *
     * @return array<string, array{path?: string, type?: string, entrypoint?: bool, version?: string, package?: string, file?: string, integrity?: string}>
     */
    public function raw(): array
    {
        $file = $this->paths->root('importmap.php');

        $isFile = is_file($file);

        if (! $isFile) {
            return [];
        }

        /** @var array<string, array{path?: string, type?: string, entrypoint?: bool, version?: string, package?: string, file?: string, integrity?: string}> */
        return require $file;
    }
}
