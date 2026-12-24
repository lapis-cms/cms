<?php

declare(strict_types=1);

namespace Lapis\Kernel;

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Tempest\Config as ImageConfig;
use Lapis\Console\TempestCommands;
use Lapis\Data\DataSchema;
use Lapis\Database\DatabaseFromEnv;
use Lapis\Database\Db;
use Lapis\Database\Migrations\LapisMigrations;
use Lapis\ErrorNotifications;
use Lapis\Http\PageCache;
use Lapis\LapisConfig;
use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
use Lapis\Routing\LoaderCache;
use Lapis\Support\Files;
use Lapis\Support\QuietExceptionReporter;
use Psr\Container\ContainerExceptionInterface;
use RuntimeException;
use Tempest\Cache\Config\FilesystemCacheConfig;
use Tempest\Console\ConsoleConfig;
use Tempest\Container\Container;
use Tempest\Core\Exceptions\ExceptionReporter;
use Tempest\Core\Exceptions\ExceptionsConfig;
use Tempest\Core\Exceptions\LoggingExceptionReporter;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\DateTime\Duration;
use Tempest\Http\Ip\TrustedProxiesConfig;
use Tempest\Http\Session\Config\FileSessionConfig;
use Tempest\Intl\IntlConfig;
use Tempest\Intl\Locale;
use Tempest\Log\Config\DailyLogConfig;
use Tempest\View\ViewComponent;
use Tempest\View\ViewConfig;

use function array_map;
use function is_file;
use function str_contains;
use function str_starts_with;
use function Tempest\env;
use function usort;

/**
 * @internal The Lapis layout on a booted Tempest container: the configs that
 * depend on the site's paths, .env and lapis.config.php (Tempest's defaults
 * come from discovery and are replaced here), then the start of the site:
 * migrations, plugins, data tables and the console.
 */
final class Configuration
{
    /**
     * @throws RuntimeException a wrong DB_CONNECTION
     * @throws ContainerExceptionInterface a service cannot be made (a broken install)
     */
    public static function apply(Container $container, Paths $paths, ?DatabaseConfig $database = null): void
    {
        $container->singleton(Paths::class, $paths);
        $config = LapisConfig::load($paths);
        $container->config($config);
        $container->singleton(ErrorNotifications::class, ErrorNotifications::resolve($config->errorNotifications));

        // Forwarding headers are read only from these proxies (none by default: Tempest resolves Request::$ip from them).
        $container->config(new TrustedProxiesConfig(proxies: $config->trustedProxies()));
        $container->config($database ?? DatabaseFromEnv::config($paths));
        self::texts($container->get(IntlConfig::class), $config, $paths);
        self::components($container->get(ViewConfig::class), $paths);

        // Images: Intervention Image, GD unless IMAGE_DRIVER names another driver (Imagick).
        // Never any metadata in what Lapis writes (a phone photo's GPS position).
        $container->config(new ImageConfig(driver: (string) env('IMAGE_DRIVER', GdDriver::class), autoOrientation: true, decodeAnimation: false, strip: true));
        $container->config(new FileSessionConfig(path: 'sessions', expiration: Duration::days($config->sessionDays)));
        // Two caches of Lapis's own: #[Cached] loaders, and pages for anonymous visitors.
        $container->config(new FilesystemCacheConfig(directory: $paths->cache('loaders'), tag: LoaderCache::TAG));
        $container->config(new FilesystemCacheConfig(directory: $paths->cache('pages'), tag: PageCache::TAG));
        $container->config(new DailyLogConfig(path: $paths->logs('lapis.log'), prefix: 'lapis'));

        $exceptions = $container->get(ExceptionsConfig::class);
        $exceptions->setReporters(array_map(
            /**
             * @param class-string<ExceptionReporter> $reporter
             * @return class-string<ExceptionReporter>
             */
            static fn (string $reporter): string => LoggingExceptionReporter::class === $reporter ? QuietExceptionReporter::class : $reporter,
            $exceptions->reporters,
        ));

        self::start($container, $config);
    }

    /**
     * The schema in step, plugins and data tables ready, the console tidied.
     *
     * @throws ContainerExceptionInterface
     */
    private static function start(Container $container, LapisConfig $config): void
    {
        DatabaseFromEnv::prepare($container->get(Db::class));

        // Lapis's tables, the plugins' and the site's: Tempest migrations, Lapis's first.
        $container->get(LapisMigrations::class)->migrate();
        $container->get(PluginRegistry::class)->boot($config); // before the data tables: plugins add some
        $container->get(DataSchema::class)->autoMigrate();

        // Tempest's migrate:fresh drops every table, Lapis's content included. The
        // other Tempest commands move out of the overview, under ./lapis tempest.
        $console = $container->has(ConsoleConfig::class);

        if ($console) {
            unset($container->get(ConsoleConfig::class)->commands['migrate:fresh']);
            TempestCommands::hide($container->get(ConsoleConfig::class));
        }
    }

    /**
     * Lapis's view components over Tempest's of the same name (<x-form>): both are vendor
     * components, and the first one discovered, Tempest's, would win. A site's own stays.
     */
    private static function components(ViewConfig $views, Paths $paths): void
    {
        foreach ($views->viewComponents as $name => $component) {
            $own = $paths->package('src', 'Components', "{$name}.view.php");
            $replaces = str_contains($component->file, '/tempest/framework/') && is_file($own);

            if ($replaces) {
                $views->viewComponents[$name] = ViewComponent::fromPath($own);
            }
        }
    }

    /**
     * Texts through Tempest's translator, in the site's language (lapis.config.php's
     * locale), English when a text has no translation. Discovery finds every
     * <name>.<locale>.yml; later files win, so they go in this order:
     * Tempest's own, Lapis's, the plugins', the site's (app/).
     */
    private static function texts(IntlConfig $intl, LapisConfig $config, Paths $paths): void
    {
        $intl->currentLocale = Locale::tryFrom($config->locale) ?? Locale::ENGLISH;
        $intl->fallbackLocale = Locale::ENGLISH;
        $app = Files::real($paths->root('app')) . '/';
        $lapis = Files::real($paths->package('lang')) . '/';
        $rank = static function (string $file) use ($app, $lapis): int {
            $real = Files::real($file);

            return match (true) {
                str_starts_with($real, $app) => 3,
                str_starts_with($real, $lapis) => 1,
                str_contains($file, '/tempest/framework/') => 0,
                default => 2,
            };
        };

        foreach ($intl->translationMessagePaths as $locale => $files) {
            usort($files, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));
            $intl->translationMessagePaths[$locale] = $files;
        }
    }
}
