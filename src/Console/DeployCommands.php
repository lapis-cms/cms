<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

/**
 * `./lapis deploy` after every code update on the server, `./lapis doctor`
 * to see whether the site is ready for production. Guide: docs/deploy.md.
 */
final readonly class DeployCommands
{
    /** The console, the site's folders and the doctor's checks. */
    public function __construct(
        private Console $console,
        private Paths $paths,
        private Doctor $doctor,
    ) {}

    /** Run after every code update on the server: vendor assets, compiled assets, uploads link, caches; then doctor. */
    #[ConsoleCommand(name: 'deploy', description: 'Run after every code update on the server: vendor assets, compiled assets, uploads link, caches; then doctor')]
    public function deploy(): ExitCode
    {
        // The database schema is migrated on every boot, this one included.
        foreach (['importmap:install', 'assets:compile', 'storage:link', 'cache:clear'] as $command) {
            $this->console->writeln("› {$command}");

            $code = $this->console->call($command);

            if (0 !== ($code instanceof ExitCode ? $code->value : $code)) {
                $this->console->error("{$command} failed: deploy stopped.");

                return ExitCode::ERROR;
            }
        }

        $this->console->writeln();

        return $this->doctor();
    }

    /** Checks whether the site is ready for production. */
    #[ConsoleCommand(name: 'doctor', description: 'Checks whether the site is ready for production')]
    public function doctor(): ExitCode
    {
        $failed = false;

        foreach ($this->doctor->checks() as [$status, $label, $detail]) {
            $mark = match ($status) {
                'ok' => '✓',
                'warn' => '!',
                'info' => '·',
                default => '✗',
            };
            $this->console->keyValue("{$mark} {$label}", $detail);
            $failed = $failed || 'fail' === $status;
        }

        $running = $this->doctor->schedulerRunning();

        if (! $running) {
            $this->console->writeln();
            $this->console->writeln('Daily backups and scheduled tasks need this cron line (crontab -e):');
            $this->console->writeln("  * * * * * cd {$this->paths->root} && php lapis schedule:run");
        }

        if ($failed) {
            $this->console->error('Some things must be fixed before going live (✗).');

            return ExitCode::ERROR;
        }

        $this->console->success('Ready to go live. Have a look at the lines marked !.');

        return ExitCode::SUCCESS;
    }
}
