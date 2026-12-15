<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Backup\BackupService;
use Lapis\Paths;
use Lapis\Support\ErrorNotifier;
use RuntimeException;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;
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

/**
 * Backups in storage/backups: one .tar.gz with the database (a consistent
 * snapshot, safe while the site runs) and the uploaded files.
 *
 * Daily backups: add `* * * * * cd /path/to/site && php lapis schedule:run`
 * to cron; `backup:daily` runs once a day and keeps the newest N (backupKeep).
 */
final readonly class BackupCommands
{
    /** The console, backup service, site paths, and error notifier. */
    public function __construct(
        private Console $console,
        private BackupService $backups,
        private Paths $paths,
        private ?ErrorNotifier $notifier = null,
    ) {}

    /** Backs up the database and uploads to storage/backups (.tar.gz). */
    #[ConsoleCommand(name: 'backup', description: 'Backs up the database and uploads to storage/backups (.tar.gz)')]
    public function backup(?string $name = null, bool $uploads = true): ExitCode
    {
        try {
            $this->runBackup($name, $uploads);
        } catch (Throwable $exception) {
            $this->console->error("The backup failed: {$exception->getMessage()}");

            return ExitCode::ERROR;
        }

        return ExitCode::SUCCESS;
    }

    /** Daily backup (run by schedule:run); keeps the newest backups per lapis.config.php backupKeep. */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'backup:daily', description: 'Daily backup (run by schedule:run); keeps the newest backups per lapis.config.php backupKeep')]
    public function daily(): ExitCode
    {
        try {
            $this->runBackup();
        } catch (Throwable $exception) {
            $this->console->error("The backup failed: {$exception->getMessage()}");
            $this->notifier?->notifyBackupFailed($exception);

            return ExitCode::ERROR;
        }

        return ExitCode::SUCCESS;
    }

    /**
     * Creates a backup and writes its result to the console.
     *
     * @throws RuntimeException
     */
    private function runBackup(?string $name = null, bool $uploads = true): void
    {
        $result = $this->backups->create($name, $uploads);
        $target = $result['path'];
        $this->console->success(sprintf('Backup done: %s (%s)', substr($target, strlen($this->paths->root) + 1), self::size((int) filesize($target))));

        foreach ($result['pruned'] as $old) {
            $this->console->writeln("  old backup deleted: {$old}");
        }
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

    /** A byte count for people: 1.2 MB. */
    private static function size(int $bytes): string
    {
        return $bytes >= 1_048_576 ? round($bytes / 1_048_576, precision: 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' kB';
    }
}
