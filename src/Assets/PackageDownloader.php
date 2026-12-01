<?php

declare(strict_types=1);

namespace Lapis\Assets;

use Lapis\Paths;
use RuntimeException;

use function array_filter;
use function array_keys;
use function array_push;
use function base64_encode;
use function file_put_contents;
use function hash;
use function hash_equals;
use function is_array;
use function is_string;
use function json_decode;
use function ltrim;
use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function rawurlencode;
use function Tempest\Support\Filesystem\create_directory_for_file;

/**
 * Downloads npm packages as ES modules from jsDelivr into assets/vendor.
 * Their own imports are rewritten to bare specifiers and downloaded too.
 *
 * Every stored file's hash goes into its importmap.php entry ('integrity',
 * like a lock file); a later download (importmap:install on a fresh checkout)
 * must match it, or nothing is written.
 */
// @mago-expect lint:cyclomatic-complexity one jsDelivr download: version lookup, files, their imports and integrity, each a small step of the same walk.
final readonly class PackageDownloader
{
    /** Where package files are downloaded from. */
    private const string CDN = 'https://cdn.jsdelivr.net';
    /** Where package versions are looked up. */
    private const string API = 'https://data.jsdelivr.com/v1/packages/npm';

    /** The site's folders and the HTTP client. */
    public function __construct(
        private Paths $paths,
        private HttpFetcher $http,
    ) {}

    /**
     * "lodash-es@^4", "@hotwired/stimulus", "lit/decorators.js" → [package, subpath, constraint]
     *
     * @return array{string, string, string}
     *
     * @throws RuntimeException
     */
    public static function parse(string $spec): array
    {
        $m = [];

        $parsed = preg_match('#^((?:@[^/@]+/)?[^/@]+)(?:@([^/]+))?(/.+)?$#', $spec, $m);

        if (! $parsed) {
            throw new RuntimeException("Invalid package name: {$spec}");
        }

        $constraint = $m[2] ?? '';

        return [$m[1] ?? '', $m[3] ?? '', '' === $constraint ? 'latest' : $constraint];
    }

    /** @throws RuntimeException */
    public function resolveVersion(string $package, string $constraint = 'latest'): string
    {
        /** @var mixed $data */
        $data = json_decode($this->get(self::API . "/{$package}/resolved?specifier=" . rawurlencode($constraint)), associative: true);
        /** @var mixed $version */
        $version = is_array($data) ? $data['version'] ?? null : null;

        if (! is_string($version)) {
            throw new RuntimeException("Could not resolve {$package}@{$constraint}");
        }

        return $version;
    }

    /**
     * Downloads one module (and, recursively, its dependencies).
     *
     * @param array<string, array<string, null|bool|string>> $entries importmap entries, updated in place
     * @return list<string> names that were added
     *
     * @throws RuntimeException
     */
    // @mago-expect lint:excessive-parameter-list,halstead one import map entry's name, package, subpath and version, plus the file and type of a CSS entry; the steps share the entries being built.
    public function require(
        string $name,
        string $package,
        string $subpath,
        string $version,
        array &$entries,
        ?string $file = null,
        string $type = 'js',
        ?string $integrity = null,
    ): array {
        $added = [];
        self::assertSafeName($name);
        self::assertSafeName($package . $subpath . (null === $file ? '' : "/{$file}"));

        $matched = 1 === preg_match('/^[0-9A-Za-z.+-]+$/', $version);

        if (! $matched) {
            throw new RuntimeException("Invalid version: {$version}");
        }

        if ('css' === $type) {
            $url = self::CDN . "/npm/{$package}@{$version}/" . ltrim($file ?? $subpath, characters: '/');
            $hash = $this->store(ImportMap::vendorPath($name, 'css'), $this->get($url), $name, $integrity);
            $entries[$name] = array_filter(['version' => $version, 'package' => $package === $name ? null : $package, 'file' => $file, 'type' => 'css', 'integrity' => $hash]);

            return [$name];
        }

        $url = self::CDN . "/npm/{$package}@{$version}{$subpath}/+esm";
        $source = $this->get($url);
        /** @var array<string, array{string, string, string}> $dependencies */
        $dependencies = [];

        // jsDelivr references dependencies as "/npm/pkg@1.2.3/sub/path/+esm".
        $source = preg_replace_callback(
            '#(["\'])/npm/((?:@[^/@"\']+/)?[^/@"\']+)@([^/"\']+)((?:/[^"\']*?)?)/\+esm\1#',
            /** @param array<array-key, string> $m */
            static function (array $m) use (&$dependencies): string {
                $depName = ($m[2] ?? '') . ($m[4] ?? '');
                $dependencies[$depName] = [$m[2] ?? '', $m[4] ?? '', $m[3] ?? ''];

                return ($m[1] ?? '') . $depName . ($m[1] ?? '');
            },
            $source,
        );

        $source = preg_replace('#//\# sourceMappingURL=.*$#m', replacement: '', subject: (string) $source) ?? throw new RuntimeException("Could not rewrite {$url}");

        // Every dependency name is checked before anything is written.
        foreach (array_keys($dependencies) as $depName) {
            self::assertSafeName($depName);
        }

        $hash = $this->store(ImportMap::vendorPath($name), $source, $name, $integrity);

        $entries[$name] = array_filter(['version' => $version, 'package' => $package . $subpath === $name ? null : $package . $subpath, 'integrity' => $hash]);
        $added[] = $name;

        foreach ($dependencies as $depName => [$depPackage, $depSubpath, $depVersion]) {
            if (($entries[$depName]['version'] ?? null) === $depVersion) {
                continue;
            }

            array_push($added, ...$this->require($depName, $depPackage, $depSubpath, $depVersion, $entries));
        }

        return $added;
    }

    /**
     * "sha384-…", as in Subresource Integrity.
     *
     * @pure
     */
    public static function integrity(string $contents): string
    {
        return 'sha384-' . base64_encode(hash('sha384', $contents, binary: true));
    }

    /**
     * Package names come from the CDN's answers too (dependencies): never a
     * path out of assets/vendor.
     *
     * @throws RuntimeException
     */
    private static function assertSafeName(string $name): void
    {
        $plain = 1 === preg_match('#^[A-Za-z0-9@][A-Za-z0-9@._/+-]*$#', $name);
        $traversal = 1 === preg_match('#(^|/)\.\.?(/|$)|//#', $name);
        $unsafe = ! $plain || $traversal;

        if ($unsafe) {
            throw new RuntimeException("Invalid package name: {$name}");
        }
    }

    /**
     * Writes the file unless it does not match the expected integrity; returns its integrity.
     *
     * @throws RuntimeException
     */
    private function store(string $logical, string $contents, string $name, ?string $expected): string
    {
        $integrity = self::integrity($contents);

        if (null !== $expected && ! hash_equals($expected, $integrity)) {
            throw new RuntimeException(
                "Integrity check failed for {$name}: importmap.php expects {$expected}, the download is {$integrity}. Nothing was written. If you trust the new file, remove the 'integrity' of {$name} from importmap.php.",
            );
        }

        $file = $this->paths->assets($logical);

        create_directory_for_file($file, permissions: 0o775);

        file_put_contents($file, $contents);

        return $integrity;
    }

    /** @throws RuntimeException */
    private function get(string $url): string
    {
        return $this->http->get($url);
    }
}
