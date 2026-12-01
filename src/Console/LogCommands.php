<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Audit\AuditLog;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

final readonly class LogCommands
{
    /** The console, the audit log and the configuration. */
    public function __construct(
        private Console $console,
        private AuditLog $log,
    ) {}

    /** Deletes the log entries older than auditLogDays. */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'log:prune', description: 'Deletes audit log entries older than auditLogDays (daily with schedule:run)')]
    public function prune(): void
    {
        $this->console->writeln("{$this->log->prune()} old log entries deleted.");
    }
}
