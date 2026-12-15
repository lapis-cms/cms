<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Backup\BackupService;
use Lapis\Backup\PullService;
use Lapis\LapisConfig;
use Lapis\Paths;
use Lapis\Support\ErrorNotifier;
use RuntimeException;
use SensitiveParameter;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;
use Tempest\Log\Logger;
use Throwable;

use function basename;
use function filemtime;
use function filesize;
use function gmdate;
use function max;
use function round;
use function sprintf;
use function strlen;
use function substr;
use function Tempest\env;
use function trim;

/**
 * Backups in storage/backups: one .tar.gz with the database (a consistent
 * snapshot, safe while the site runs) and the uploaded files.
 *
 * Daily backups: add `* * * * * cd /path/to/site && php lapis schedule:run`
 * to cron; `backup:daily` runs once a day and keeps the newest N (backupKeep).
 * With backupOffsite each backup is uploaded there too.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect the backup:* and pull commands, each short; grouped as Tempest groups commands.
final readonly class BackupCommands
{
    /** The console, backup service, pull service, site paths, configuration (backupOffsite), log, and error notifier. */
    // @mago-expect lint:excessive-parameter-list DI services injected by Tempest.
    public function __construct(
        private Console $console,
        private BackupService $backups,
        private PullService $puller,
        private Paths $paths,
        private LapisConfig $config,
        private Logger $logger,
        private ?ErrorNotifier $notifier = null,
    ) {}

    /** Backs up the database and uploads to storage/backups (.tar.gz), and to backupOffsite unless --offsite=false. */
    #[ConsoleCommand(name: 'backup', description: 'Backs up the database and uploads to storage/backups (.tar.gz), and offsite (backupOffsite)')]
    // @mago-expect lint:no-boolean-flag-parameter mirrors `./lapis backup --uploads=false --offsite=false`.
    public function backup(?string $name = null, bool $uploads = true, bool $offsite = true): ExitCode
    {
        try {
            $target = $this->runBackup($name, $uploads);
        } catch (Throwable $exception) {
            $this->console->error("The backup failed: {$exception->getMessage()}");

            return ExitCode::ERROR;
        }

        return $offsite ? $this->offsite($target) : ExitCode::SUCCESS;
    }

    /** Uploads a backup in storage/backups to backupOffsite. */
    #[ConsoleCommand(name: 'backup:push', description: 'Uploads a backup in storage/backups to the offsite target (backupOffsite)')]
    public function push(string $name): ExitCode
    {
        $file = $this->backups->find($name);

        if (null === $this->config->backupOffsite) {
            $this->console->error('No offsite target: set backupOffsite in lapis.config.php.');

            return ExitCode::INVALID;
        }

        if (null === $file) {
            $this->console->error("No such backup: {$name}. List: ./lapis backup:list");

            return ExitCode::INVALID;
        }

        return $this->offsite($file);
    }

    /** Daily backup (run by schedule:run); keeps the newest backups per lapis.config.php backupKeep. */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'backup:daily', description: 'Daily backup (run by schedule:run); keeps the newest backups per lapis.config.php backupKeep')]
    public function daily(): ExitCode
    {
        try {
            $target = $this->runBackup();
        } catch (Throwable $exception) {
            $this->console->error("The backup failed: {$exception->getMessage()}");
            $this->notifier?->notifyBackupFailed($exception);

            return ExitCode::ERROR;
        }

        return $this->offsite($target);
    }

    /**
     * Creates a backup and writes its result to the console.
     *
     * @throws RuntimeException
     */
    private function runBackup(?string $name = null, bool $uploads = true): string
    {
        $result = $this->backups->create($name, $uploads);
        $target = $result['path'];
        $this->console->success(sprintf('Backup done: %s (%s)', substr($target, strlen($this->paths->root) + 1), self::size((int) filesize($target))));

        foreach ($result['pruned'] as $old) {
            $this->console->writeln("  old backup deleted: {$old}");
        }

        return $target;
    }

    /** Lists backups in storage/backups. */
    #[ConsoleCommand(name: 'backup:list', description: 'Lists backups in storage/backups')]
    public function list(): void
    {
        $files = BackupService::files($this->paths);

        if ([] === $files) {
            $this->console->writeln('No backups yet. Make one: ./lapis backup');

            return;
        }

        foreach ($files as $file) {
            $this->console->keyValue(basename($file), gmdate('Y-m-d H:i', (int) filemtime($file)) . ' UTC · ' . self::size((int) filesize($file)));
        }
    }

    /** Restores the database (and uploads) from a backup in storage/backups. */
    #[ConsoleCommand(name: 'backup:restore', description: 'Restores the database (and uploads) from a backup in storage/backups')]
    public function restore(string $name, bool $force = false): ExitCode
    {
        $file = $this->backups->find($name);

        if (null === $file) {
            $this->console->error("No such backup: {$name}. List: ./lapis backup:list");

            return ExitCode::INVALID;
        }

        $refused = ! $force && ! $this->console->confirm('The current content will be lost. Restore?', default: false);

        if ($refused) {
            return ExitCode::CANCELLED;
        }

        try {
            $result = $this->backups->restore($file);
        } catch (Throwable $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::ERROR;
        }

        foreach ($result['skipped'] as $skipped) {
            $this->console->writeln("  skipped (not an upload type): {$skipped}");
        }

        if ($result['uploads'] > 0) {
            $this->console->writeln("  {$result['uploads']} uploaded files restored");
        }

        $this->console->success('Restored: ' . basename($file));

        return ExitCode::SUCCESS;
    }

    /** Pulls the database and uploads from a remote Lapis site into this installation. */
    #[ConsoleCommand(name: 'pull', description: 'Pulls the database and uploads from a remote Lapis site (url or LAPIS_PULL_URL, --key or LAPIS_PULL_KEY)')]
    public function pull(
        ?string $url = null,
        #[SensitiveParameter]
        ?string $key = null,
        // @mago-expect lint:no-boolean-flag-parameter mirrors `./lapis pull --uploads=false`.
        bool $uploads = true,
        // @mago-expect lint:no-boolean-flag-parameter mirrors `./lapis pull --force`.
        bool $force = false,
        bool $backup = true,
    ): ExitCode {
        $rawUrl = trim((string) ($url ?? env('LAPIS_PULL_URL', default: '')));
        $rawKey = trim((string) ($key ?? env('LAPIS_PULL_KEY', default: '')));

        try {
            $normalizedUrl = PullService::normalizeUrl($rawUrl);
        } catch (RuntimeException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        if ('' === $rawKey) {
            $this->console->error('Missing pull API key: pass --key=... or set LAPIS_PULL_KEY in .env.');

            return ExitCode::INVALID;
        }

        $production = PullService::isProduction();

        if ($production && ! $force) {
            $this->console->error('Refusing to pull in production. Pass --force to override.');

            return ExitCode::INVALID;
        }

        $scope = $uploads ? 'database and uploads' : 'database';
        $refused = ! $force && ! $this->console->confirm("This replaces the local {$scope} with content from {$normalizedUrl}. Continue?", default: false);

        if ($refused) {
            return ExitCode::CANCELLED;
        }

        try {
            $result = $this->puller->pull($normalizedUrl, $rawKey, uploads: $uploads, backup: $backup);
        } catch (Throwable $exception) {
            $this->console->error("Pull failed: {$exception->getMessage()}");

            return ExitCode::ERROR;
        }

        if (null !== $result['backup']) {
            $this->console->writeln('  local safety backup: ' . substr($result['backup'], strlen($this->paths->root) + 1));
        }

        foreach ($result['skipped'] as $skipped) {
            $this->console->writeln("  skipped (not an upload type): {$skipped}");
        }

        if ($result['uploads'] > 0) {
            $this->console->writeln("  {$result['uploads']} uploaded files restored");
        }

        $this->console->success(sprintf('Pulled from %s (%s)', $normalizedUrl, self::size($result['bytes'])));

        return ExitCode::SUCCESS;
    }

    /** Uploads to backupOffsite (if set); a failure is logged and an error, the local backup stays. */
    private function offsite(string $file): ExitCode
    {
        $target = $this->config->backupOffsite;

        if (null === $target) {
            return ExitCode::SUCCESS;
        }

        try {
            $pruned = $this->backups->pushOffsite($file);
        } catch (Throwable $exception) {
            $message = "Offsite backup to {$target->name()} failed (the local backup is kept): {$exception->getMessage()}";
            $this->console->error($message);
            $this->logger->error($message);

            return ExitCode::ERROR;
        }

        $this->console->success("Uploaded to {$target->name()}");

        foreach ($pruned as $old) {
            $this->console->writeln("  old offsite backup deleted: {$old}");
        }

        return ExitCode::SUCCESS;
    }

    /** A byte count for people: 1.2 MB. */
    private static function size(int $bytes): string
    {
        return $bytes >= 1_048_576 ? round($bytes / 1_048_576, precision: 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' kB';
    }
}
