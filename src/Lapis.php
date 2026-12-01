<?php

declare(strict_types=1);

namespace Lapis;

use Lapis\Console\TempestCommands;
use Lapis\Kernel\Configuration;
use Lapis\Kernel\DiscoveryLocations;
use Psr\Container\ContainerExceptionInterface;
use RuntimeException;
use Tempest\Console\ConsoleApplication;
use Tempest\Container\Container;
use Tempest\Core\Tempest;
use Tempest\Router\HttpApplication;

use function array_map;
use function array_values;
use function is_array;
use function rtrim;
use function strval;

/**
 * Entry point of a Lapis site.
 *
 *   public/index.php:  Lapis::web(dirname(__DIR__))->run();
 *   ./lapis:           Lapis::console(__DIR__)->run();
 *
 * Lapis uses Tempest as its kernel (container, discovery, router, views,
 * database, console) with its own project layout:
 *
 *   assets/  components/  pages/  data/  forms/  app/  storage/{content,cache,uploads,logs}/  public/
 */
final class Lapis
{
    /** The package's version. */
    public const string VERSION = '1.0.0';

    /**
     * @param string|null $kernelRoot Tempest's root (composer.json, vendor, .env); defaults to $root.
     *                                Differs only when the site lives inside another project, like
     *                                the package's own test site.
     * @param string|null $storage    defaults to {$root}/storage
     *
     * @throws RuntimeException a wrong DB_CONNECTION
     * @throws ContainerExceptionInterface a service cannot be made (a broken install)
     */
    public static function web(string $root, ?string $kernelRoot = null, ?string $storage = null): HttpApplication
    {
        return self::boot($root, $kernelRoot, $storage)->get(HttpApplication::class);
    }

    /**
     * @throws RuntimeException a wrong DB_CONNECTION
     * @throws ContainerExceptionInterface a service cannot be made (a broken install)
     */
    public static function console(string $root, ?string $kernelRoot = null, ?string $storage = null): ConsoleApplication
    {
        // ./lapis tempest <command> … runs a Tempest command (see Console\TempestCommands).
        /** @var mixed $argv */
        $argv = $_SERVER['argv'] ?? null;

        if (is_array($argv)) {
            $_SERVER['argv'] = TempestCommands::arguments(array_values(array_map(strval(...), $argv)));
        }

        return self::boot($root, $kernelRoot, $storage)->get(ConsoleApplication::class);
    }

    /**
     * Tempest booted on the site, with the Lapis layout applied (see Kernel\Configuration).
     *
     * @throws RuntimeException a wrong DB_CONNECTION
     * @throws ContainerExceptionInterface a service cannot be made (a broken install)
     */
    public static function boot(string $root, ?string $kernelRoot = null, ?string $storage = null): Container
    {
        $paths = new Paths(rtrim($root, characters: '/'), null === $storage ? null : rtrim($storage, characters: '/'));
        $paths->ensureStorage();
        $kernelRoot = rtrim($kernelRoot ?? $paths->root, characters: '/');

        $container = Tempest::boot(
            root: $kernelRoot,
            discoveryLocations: DiscoveryLocations::of($paths, $kernelRoot),
            internalStorage: $paths->cache('tempest'),
        );
        Configuration::apply($container, $paths);

        return $container;
    }
}
