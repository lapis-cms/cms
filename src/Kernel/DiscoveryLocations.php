<?php

declare(strict_types=1);

namespace Lapis\Kernel;

use Lapis\Paths;
use Tempest\Discovery\DiscoveryLocation;

use function array_any;
use function array_keys;
use function array_map;
use function array_push;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_string;
use function rtrim;
use function str_starts_with;
use function strval;
use function Tempest\Support\Filesystem\read_json;
use function trim;

/**
 * @internal What Tempest's discovery looks at besides the site's composer.json
 * namespaces (App\ in app/, as in any Tempest app): Lapis's texts, the plugins, the site's
 * view components, and the app/ of a site that lives inside another project.
 *
 * A plugin keeps its PHP in its PSR-4 folder (src/), its texts in lang/
 * (messages.<locale>.yml) and its view components in components/, as a site does.
 *
 * @phpstan-type Package array{requires: list<string>, path: string, psr4: list<array{0: string, 1: string}>}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect which folders Tempest discovers: the site, Lapis and the installed plugins, read from Composer's data.
final class DiscoveryLocations
{
    /** The folders of a plugin besides its PHP: texts and view components. */
    private const array FOLDERS = ['lang' => 'Lang', 'components' => 'Components'];

    /** @return list<DiscoveryLocation> */
    public static function of(Paths $paths, string $kernelRoot): array
    {
        $locations = self::plugins($kernelRoot);

        // Lapis's own texts: Tempest discovers the package's src/, not its lang/.
        $locations[] = new DiscoveryLocation('Lapis\\Lang\\', $paths->package('lang'));

        // A site inside another project (the package's own test site) has no composer.json
        // of its own: that project's autoloader loads App\, and its folder is named here.
        $insideProject = $kernelRoot !== $paths->root;
        $siteApp = $insideProject && is_dir($paths->root('app'));

        if ($siteApp) {
            // A namespace prefix, not a class: ::class cannot name it.
            // @mago-expect lint:no-literal-namespace-string
            $locations[] = new DiscoveryLocation('App\\', $paths->root('app'));
        }

        // A plugin's own tests: the plugin is that project. Tempest finds its src/, not lang/ or components/.
        $project = $insideProject ? self::package(read_json("{$kernelRoot}/composer.json"), $kernelRoot) : null;

        if (null !== $project && self::isPlugin($project)) {
            array_push($locations, ...self::folders($project));
        }

        // View components (x-*.view.php) live in components/, outside any PSR-4 namespace.
        $isDir = is_dir($paths->components());

        if ($isDir) {
            $locations[] = new DiscoveryLocation('Site\\Components', $paths->components());
        }

        return $locations;
    }

    /**
     * Tempest only discovers packages that require tempest/* directly. Lapis
     * plugins require lapis/cms, so their folders are added here.
     *
     * @return list<DiscoveryLocation>
     */
    public static function plugins(string $kernelRoot): array
    {
        $locations = [];

        foreach (self::packages($kernelRoot) as $package) {
            if (! self::requiresLapis($package)) {
                continue;
            }

            if (! self::requiresTempest($package)) {
                foreach ($package['psr4'] as [$namespace, $dir]) {
                    $locations[] = new DiscoveryLocation($namespace, $package['path'] . '/' . trim($dir, characters: '/'));
                }
            }

            // Always discover a plugin's lang/ and components/, even when Tempest discovers its src/.
            array_push($locations, ...self::folders($package));
        }

        return $locations;
    }

    /**
     * Whether a package is a Lapis plugin (requires lapis/cms).
     *
     * @param Package $package
     *
     * @pure
     */
    private static function isPlugin(array $package): bool
    {
        return self::requiresLapis($package);
    }

    /**
     * @param Package $package
     *
     * @pure
     */
    private static function requiresLapis(array $package): bool
    {
        return in_array('lapis/cms', $package['requires'], strict: true);
    }

    /**
     * @param Package $package
     *
     * @pure
     */
    private static function requiresTempest(array $package): bool
    {
        return array_any($package['requires'], static fn (string $r): bool => str_starts_with($r, 'tempest/'));
    }

    /**
     * A plugin's lang/ and components/, those it has.
     *
     * @param Package $package
     *
     * @return list<DiscoveryLocation>
     */
    private static function folders(array $package): array
    {
        $namespace = $package['psr4'][0][0] ?? 'LapisPlugin\\';
        $locations = [];

        foreach (self::FOLDERS as $folder => $suffix) {
            $dir = "{$package['path']}/{$folder}";
            $isDir = is_dir($dir);

            if ($isDir) {
                $locations[] = new DiscoveryLocation("{$namespace}{$suffix}\\", $dir);
            }
        }

        return $locations;
    }

    /**
     * The installed packages (vendor/composer/installed.json).
     *
     * @return list<Package>
     */
    private static function packages(string $kernelRoot): array
    {
        $installed = "{$kernelRoot}/vendor/composer/installed.json";
        $exists = is_file($installed);
        /** @var mixed $data */
        $data = $exists ? read_json($installed) : [];
        $packages = [];

        /** @var mixed $package */
        foreach (is_array($data) && is_array($data['packages'] ?? null) ? $data['packages'] : [] as $package) {
            if (! is_array($package)) {
                continue;
            }

            $path = "{$kernelRoot}/vendor/composer/" . (is_string($package['install-path'] ?? null) ? $package['install-path'] : '');
            $packages[] = self::package($package, $path);
        }

        return $packages;
    }

    /**
     * What a package requires and its PSR-4 folders, from its composer.json (or installed.json entry).
     *
     * @param array<array-key, mixed> $package
     *
     * @return Package
     */
    private static function package(array $package, string $path): array
    {
        $psr4 = [];

        /** @var mixed $autoload */
        $autoload = $package['autoload'] ?? null;
        /** @var mixed $psr4Map */
        $psr4Map = is_array($autoload) ? $autoload['psr-4'] ?? null : null;

        /** @var mixed $dirs */
        foreach (is_array($psr4Map) ? $psr4Map : [] as $namespace => $dirs) {
            /** @var mixed $dir */
            foreach (is_array($dirs) ? $dirs : [$dirs] as $dir) {
                if (! is_string($dir)) {
                    continue;
                }

                $psr4[] = [(string) $namespace, $dir];
            }
        }

        return [
            'requires' => array_map(strval(...), array_keys(is_array($package['require'] ?? null) ? $package['require'] : [])),
            'path' => rtrim($path, characters: '/'),
            'psr4' => $psr4,
        ];
    }
}
