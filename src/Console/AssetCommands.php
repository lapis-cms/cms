<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Assets\AssetMapper;
use Lapis\Assets\ImportMap;
use Lapis\Assets\PackageDownloader;
use Lapis\Events\AssetsCompiling;
use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Throwable;

use function array_key_exists;
use function count;
use function explode;
use function is_file;
use function ltrim;
use function Tempest\EventBus\event;
use function unlink;

// @mago-expect lint:cyclomatic-complexity the importmap:* and assets:* commands, each short; grouped as Tempest groups commands.
final readonly class AssetCommands
{
    /** The console, the import map, the assets, the site's folders and the package downloader. */
    public function __construct(
        private Console $console,
        private ImportMap $importMap,
        private AssetMapper $assets,
        private Paths $paths,
        private PackageDownloader $downloader,
    ) {}

    /**
     * ./lapis importmap:require lit
     * ./lapis importmap:require "canvas-confetti@^1.9"
     * ./lapis importmap:require swiper --css=swiper-bundle.min.css
     */
    #[ConsoleCommand(name: 'importmap:require', description: 'Downloads an npm package into assets/vendor and adds it to importmap.php')]
    public function require(string $package, ?string $css = null): ExitCode
    {
        $downloader = $this->downloader;
        $entries = $this->importMap->raw();

        try {
            [$name, $subpath, $constraint] = PackageDownloader::parse($package);
            $version = $downloader->resolveVersion($name, $constraint);

            $added = null === $css
                ? $downloader->require($name . $subpath, $name, $subpath, $version, $entries)
                : $downloader->require($name . '/' . ltrim($css, characters: '/'), $name, '', $version, $entries, file: $css, type: 'css');
        } catch (Throwable $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::ERROR;
        }

        $this->importMap->write($entries);

        foreach ($added as $item) {
            $this->console->writeln("  + {$item}@" . (string) ($entries[$item]['version'] ?? '?'));
        }

        $this->console->success("{$name}@{$version} added. Usage: import … from '{$name}{$subpath}';");

        return ExitCode::SUCCESS;
    }

    /** Removes a package from importmap.php and assets/vendor. */
    #[ConsoleCommand(name: 'importmap:remove', description: 'Removes a package from importmap.php and assets/vendor')]
    public function remove(string $name): ExitCode
    {
        $entries = $this->importMap->raw();

        if (! array_key_exists($name, $entries)) {
            $this->console->error("No such entry: {$name}");

            return ExitCode::INVALID;
        }

        $type = $entries[$name]['type'] ?? 'js';
        $file = $this->paths->assets(ImportMap::vendorPath($name, $type));

        $isFile = is_file($file);

        if ($isFile) {
            unlink($file);
        }
        unset($entries[$name]);
        $this->importMap->write($entries);
        $this->console->success("{$name} removed.");

        return ExitCode::SUCCESS;
    }

    /** Downloads all packages listed in importmap.php (e.g. after a fresh checkout). */
    #[ConsoleCommand(name: 'importmap:install', description: 'Downloads all packages listed in importmap.php (e.g. after a fresh checkout)')]
    public function install(): ExitCode
    {
        $downloader = $this->downloader;
        $entries = $this->importMap->raw();

        foreach ($this->importMap->raw() as $name => $entry) {
            $version = $entry['version'] ?? null;

            if (null === $version) {
                continue;
            }

            $type = $entry['type'] ?? 'js';

            $isFile = is_file($this->paths->assets(ImportMap::vendorPath($name, $type)));

            if ($isFile) {
                continue;
            }

            $package = $entry['package'] ?? null;
            $integrity = $entry['integrity'] ?? null;

            try {
                [$pkg, $subpath] = PackageDownloader::parse($package ?? ('css' === $type ? explode('/', $name)[0] : $name));
                $downloader->require($name, $pkg, $subpath, $version, $entries, file: $entry['file'] ?? null, type: $type, integrity: $integrity);
                $this->console->writeln("  ↓ {$name}@{$version}" . (null === $integrity ? ' (integrity recorded)' : ' (integrity ok)'));
            } catch (Throwable $exception) {
                $this->console->error($exception->getMessage());

                return ExitCode::ERROR;
            }
        }

        $this->importMap->write($entries);
        $this->console->success('All packages installed.');

        return ExitCode::SUCCESS;
    }

    /** Shows the import map entries. */
    #[ConsoleCommand(name: 'importmap:list', description: 'Shows the import map entries')]
    public function list(): void
    {
        foreach ($this->importMap->entries() as $name => $entry) {
            $this->console->keyValue($name, ($entry['version'] ? "{$entry['version']} · " : '') . $entry['path'] . ($entry['entrypoint'] ? ' (entrypoint)' : ''));
        }
    }

    /** Writes versioned assets to public/assets for production. */
    #[ConsoleCommand(name: 'assets:compile', description: 'Writes versioned assets to public/assets for production')]
    public function compile(): ExitCode
    {
        // Plugins build their files into assets/ first (e.g. CSS from a compiler).
        $event = new AssetsCompiling();
        event($event);

        if ([] !== $event->failures) {
            foreach ($event->failures as $failure) {
                $this->console->error($failure);
            }

            $this->console->error('Nothing was compiled: public/assets is unchanged.');

            return ExitCode::ERROR;
        }

        $manifest = $this->assets->compile();
        $this->console->success(count($manifest) . ' files written to public/assets.');

        return ExitCode::SUCCESS;
    }

    /** Removes compiled assets from public/assets (back to dev serving). */
    #[ConsoleCommand(name: 'assets:clear', description: 'Removes compiled assets from public/assets (back to dev serving)')]
    public function clear(): void
    {
        $this->assets->clearCompiled();
        $this->console->success('public/assets removed.');
    }
}
