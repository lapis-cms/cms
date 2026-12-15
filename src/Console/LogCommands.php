<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Audit\AuditLog;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

use function file_put_contents;
use function in_array;
use function mb_strtolower;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;

final readonly class LogCommands
{
    /** The console and the audit log. */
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

    /** Exports the audit log as CSV or JSON, to stdout or --output=path. */
    #[ConsoleCommand(name: 'log:export', description: 'Exports the audit log as CSV or JSON (--format=csv|json, --output=path, --action=..., --from=YYYY-MM-DD, --to=YYYY-MM-DD)')]
    public function export(
        string $format = 'csv',
        ?string $output = null,
        ?string $action = null,
        ?string $from = null,
        ?string $to = null,
    ): ExitCode {
        $format = mb_strtolower(trim($format));

        if (! in_array($format, ['csv', 'json'], strict: true)) {
            $this->console->error("Unknown format: {$format}. Use csv or json.");

            return ExitCode::INVALID;
        }

        $content = 'json' === $format
            ? $this->log->json(action: $action, from: $from, to: $to)
            : $this->log->csv(action: $action, from: $from, to: $to);

        $target = null === $output ? '' : trim($output);

        if ('' !== $target) {
            create_directory_for_file($target, permissions: 0o775);
            file_put_contents($target, $content);
            $this->console->success("Exported audit log to {$target}.");

            return ExitCode::SUCCESS;
        }

        $this->console->write($content);

        return ExitCode::SUCCESS;
    }
}
