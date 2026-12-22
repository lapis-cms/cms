<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Assets\ImportMap;
use Lapis\Assets\PackageDownloader;
use Lapis\Backup\BackupService;
use Lapis\Database\Db;
use Lapis\Events\DoctorChecking;
use Lapis\Http\McpController;
use Lapis\LapisConfig;
use Lapis\Mail\MailStatus;
use Lapis\Media\ImageProcessor;
use Lapis\Paths;
use Lapis\Support\Files;
use PharData;
use Tempest\Database\Config\DatabaseDialect;
use Throwable;

use function array_filter;
use function array_keys;
use function array_map;
use function class_exists;
use function count;
use function extension_loaded;
use function file_exists;
use function file_get_contents;
use function function_exists;
use function gmdate;
use function hash_equals;
use function implode;
use function ini_get;
use function is_dir;
use function is_file;
use function is_writable;
use function max;
use function sprintf;
use function str_starts_with;
use function strlen;
use function Tempest\Clock\now;
use function Tempest\Container\get;
use function Tempest\env;
use function Tempest\EventBus\event;
use function Tempest\internal_storage_path;
use function version_compare;

use const PHP_VERSION;

/**
 * What `./lapis doctor` checks: the server, the site's settings, its files and
 * its content, then what plugins add (DoctorChecking).
 *
 * @phpstan-type Check array{0: 'ok'|'warn'|'fail'|'info', 1: string, 2: string}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect a checklist: every check is one line of conditions, grouped by topic in its own method.
final readonly class Doctor
{
    /** The services that are checked. */
    // @mago-expect lint:excessive-parameter-list the services doctor asks, autowired.
    public function __construct(
        private Paths $paths,
        private Db $db,
        private ImportMap $importMap,
        private MailStatus $mail,
        private ImageProcessor $images,
        private LapisConfig $config,
    ) {}

    /** @return list<Check> */
    public function checks(): array
    {
        $production = env('ENVIRONMENT', default: 'local') === 'production';
        $event = new DoctorChecking($production);
        event($event);

        return [
            ...$this->server(),
            ...$this->images(),
            ...$this->settings($production),
            ...$this->files($production),
            ...$this->integrity(),
            ...$this->content($production),
            ...get(UpdateChecker::class)->checks(),
            $this->offsite($production),
            ...$event->checks,
        ];
    }

    /** Whether schedule:run ran in the last hour (cron is set up). */
    public function schedulerRunning(): bool
    {
        $ran = Files::modified(internal_storage_path('scheduler/last-schedule-run.cache.php'));

        return $ran > (now()->getTimestamp()->getSeconds() - 3600);
    }

    /**
     * PHP and the extensions Lapis needs.
     *
     * @return list<Check>
     */
    private function server(): array
    {
        $checks = [];
        $checks[] = version_compare(PHP_VERSION, version2: '8.5.0', operator: '>=')
            ? ['ok', 'PHP', PHP_VERSION]
            : ['fail', 'PHP', PHP_VERSION . ' – 8.5 or newer is needed'];

        // The PDO driver of the database this site uses.
        $driver = match ($this->db->dialect()) {
            DatabaseDialect::MYSQL => 'pdo_mysql',
            DatabaseDialect::POSTGRESQL => 'pdo_pgsql',
            default => 'pdo_sqlite',
        };

        foreach ([$driver => 'database', 'dom' => 'sanitizing', 'intl' => 'paths without accents'] as $extension => $why) {
            $checks[] = extension_loaded($extension) ? ['ok', "ext-{$extension}", $why] : ['fail', "ext-{$extension}", "missing ({$why})"];
        }

        $checks[] = function_exists('exif_read_data') ? ['ok', 'ext-exif', 'rotating phone photos'] : ['warn', 'ext-exif', 'missing: phone photos may appear rotated'];
        $phar = class_exists(PharData::class);
        $zlib = extension_loaded('zlib');
        $checks[] = $phar && $zlib
            ? ['ok', 'Backup (phar, zlib)', 'tar.gz']
            : ['fail', 'Backup (phar, zlib)', 'missing: ./lapis backup does not work'];

        return $checks;
    }

    /**
     * The image driver and how big a photo the memory limit allows.
     *
     * @return list<Check>
     */
    private function images(): array
    {
        $driver = $this->images->driver();
        $webp = $this->images->webp();
        $avif = $this->images->avif();
        $limit = ini_get('memory_limit');
        // Images are processed in web requests, which use far less memory than this CLI process.
        $webAvailable = ImageProcessor::availableInWebRequest();
        $megapixels = null === $webAvailable ? null : ImageProcessor::maxMegapixels(available: $webAvailable);

        return [
            match (true) {
                null === $driver => ['warn', 'Images', 'no image driver (ext-gd, or ext-imagick with IMAGE_DRIVER): images are shown in their original size'],
                $webp => ['ok', "Images ({$driver})", 'WebP variants' . ($avif ? ', AVIF too' : '')],
                default => ['warn', "Images ({$driver})", 'no WebP: JPEG/PNG variants are made'],
            },
            match (true) {
                null === $megapixels => ['ok', 'Memory (images)', 'memory_limit is unlimited'],
                $megapixels >= 40 => ['ok', 'Memory (images)', sprintf('memory_limit %s: photos up to about %d MP', $limit, (int) $megapixels)],
                default => [
                    'warn',
                    'Memory (images)',
                    sprintf('memory_limit %s: photos up to about %d MP; phones today can take 48 MP – 256M is recommended', $limit, (int) $megapixels),
                ],
            },
        ];
    }

    /**
     * ENVIRONMENT, SIGNING_KEY and BASE_URI.
     *
     * @return list<Check>
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the site runs in production, which turns warnings into failures.
    private function settings(bool $production): array
    {
        $key = (string) env('SIGNING_KEY', default: '');
        $base = $this->mail->baseUri();
        $notProduction = $production ? 'fail' : 'warn';

        $checks = [
            $production
                ? ['ok', 'ENVIRONMENT', 'production']
                : ['warn', 'ENVIRONMENT', (string) env('ENVIRONMENT', default: 'local') . ' – in production: production (page cache, no debug page)'],
            strlen($key) >= 32 ? ['ok', 'SIGNING_KEY', 'set'] : ['fail', 'SIGNING_KEY', 'missing or short – ./lapis setup creates one'],
            match (true) {
                str_starts_with($base, 'https://') => ['ok', 'BASE_URI', $base],
                // The session cookie gets the Secure flag only with an https:// BASE_URI.
                '' === $base => [$notProduction, 'BASE_URI', 'not set: the session cookie goes out without Secure; password reset needs it too'],
                default => [$notProduction, 'BASE_URI', "{$base} – needs https:// (editing, the Secure session cookie)"],
            },
        ];

        if (false !== $this->config->mcp) {
            $mode = 'read-only' === $this->config->mcp ? 'read-only' : 'full';
            $hasStatic = McpController::hasConfiguredKey();
            $authInfo = $hasStatic ? 'OAuth 2.1 + static key' : 'OAuth 2.1';
            $checks[] = $production && ! str_starts_with($base, 'https://')
                ? ['fail', 'MCP', "enabled ({$mode}) at /_lapis/mcp – OAuth 2.1 requires an https:// BASE_URI in production"]
                : ['ok', 'MCP', "enabled ({$mode}, {$authInfo}) at /_lapis/mcp"];
        }

        return $checks;
    }

    /**
     * Writable storage, compiled assets, installed packages and the uploads link.
     *
     * @return list<Check>
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the site runs in production, which turns notes into warnings.
    private function files(bool $production): array
    {
        $checks = [];
        $notice = $production ? 'warn' : 'info';

        foreach (['content', 'cache', 'uploads', 'logs'] as $dir) {
            $path = $this->paths->storage($dir);
            $isDir = is_dir($path);
            $writable = is_writable($path);
            $checks[] = $isDir && $writable ? ['ok', "storage/{$dir}", 'writable'] : ['fail', "storage/{$dir}", 'not writable by the web server'];
        }

        $manifest = is_file($this->paths->public('assets/manifest.json'));
        $checks[] = $manifest
            ? ['ok', 'Assets', 'compiled (public/assets)']
            : [$notice, 'Assets', 'not compiled – ./lapis assets:compile (otherwise PHP serves them)'];

        $missing = array_filter(
            $this->importMap->entries(),
            /** @param array{path: string, version: ?string, ...} $e */
            fn (array $e): bool => null === $e['version'] ? false : ! is_file($this->paths->assets($e['path'])),
        );
        $checks[] = [] === $missing
            ? ['ok', 'Importmap packages', 'installed']
            : ['fail', 'Importmap packages', 'missing: ' . implode(', ', array_keys($missing)) . ' – ./lapis importmap:install'];

        $linked = file_exists($this->paths->public('uploads'));
        $checks[] = $linked
            ? ['ok', 'public/uploads', 'served by the web server']
            : [$notice, 'public/uploads', 'no link – ./lapis storage:link (otherwise PHP serves them)'];

        return $checks;
    }

    /**
     * Whether a downloaded package changed on disk since its hash was recorded (or was never recorded).
     *
     * @return list<Check>
     */
    private function integrity(): array
    {
        $changed = [];
        $unpinned = [];

        foreach ($this->importMap->raw() as $name => $entry) {
            $file = $this->paths->assets(ImportMap::vendorPath($name, $entry['type'] ?? 'js'));
            $exists = is_file($file);
            $integrity = $entry['integrity'] ?? null;

            if (null === ($entry['version'] ?? null) || ! $exists) {
                continue;
            }

            if (null === $integrity) {
                $unpinned[] = $name;

                continue;
            }

            $same = hash_equals($integrity, PackageDownloader::integrity((string) file_get_contents($file)));

            if (! $same) {
                $changed[] = $name;
            }
        }

        return [match (true) {
            [] !== $changed => ['fail', 'Importmap integrity', 'changed since download: ' . implode(', ', $changed) . ' – delete the file and run ./lapis importmap:install'],
            [] !== $unpinned => ['warn', 'Importmap integrity', 'no hash recorded: ' . implode(', ', $unpinned) . ' – ./lapis importmap:require <name> again records one'],
            default => ['ok', 'Importmap integrity', 'matches importmap.php'],
        }];
    }

    /**
     * Editors, e-mail, backups and the scheduler that makes them.
     *
     * @return list<Check>
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the site runs in production, which turns notes into warnings.
    private function content(bool $production): array
    {
        $editors = (int) $this->db->value('SELECT COUNT(*) FROM users');
        $mail = $this->mail->configured();
        $backups = BackupService::files($this->paths);
        $latest = [] === $backups ? null : max(array_map(Files::modified(...), $backups));
        $twoDaysAgo = now()->getTimestamp()->getSeconds() - (2 * 86_400);
        $scheduler = $this->schedulerRunning();

        return [
            $editors > 0 ? ['ok', 'Editors', (string) $editors] : ['fail', 'Editors', 'none – ./lapis user:create'],
            $mail
                ? ['ok', 'E-mail', 'configured: password reset is available']
                : ['info', 'E-mail', 'not configured: passwords only from the console (./lapis user:password)'],
            match (true) {
                null === $latest => ['warn', 'Backup', 'none yet – ./lapis backup; cron for daily backups (below)'],
                $latest < $twoDaysAgo => ['warn', 'Backup', 'the latest is from ' . gmdate('Y-m-d', $latest) . ' – is cron running (schedule:run)?'],
                default => ['ok', 'Backup', 'the latest: ' . gmdate('Y-m-d H:i', $latest) . ' UTC'],
            },
            $scheduler
                ? ['ok', 'Scheduler', 'running (daily backup)']
                : [$production ? 'warn' : 'info', 'Scheduler', 'not running – see the cron line below'],
        ];
    }

    /**
     * Whether backups are copied off the server, and whether the target answers.
     *
     * @return Check
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the site runs in production, which turns a note into a warning.
    private function offsite(bool $production): array
    {
        $target = $this->config->backupOffsite;

        if (null === $target) {
            return [$production ? 'warn' : 'info', 'Offsite backup', 'not set up: if the server is lost, so are its backups – backupOffsite in lapis.config.php'];
        }

        try {
            $count = count($target->list());
        } catch (Throwable $exception) {
            return ['warn', 'Offsite backup', "{$target->name()} unreachable: {$exception->getMessage()}"];
        }

        return ['ok', 'Offsite backup', "{$target->name()}: {$count} files"];
    }
}
