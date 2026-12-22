<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Webhooks\Outbox;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

use function in_array;

final readonly class WebhookCommands
{
    /** The console and the webhook outbox. */
    public function __construct(
        private Console $console,
        private Outbox $outbox,
    ) {}

    /** Sends the webhook deliveries that are due (new ones and retries). */
    #[Schedule(Every::MINUTE)]
    #[ConsoleCommand(name: 'webhooks:process', description: 'Sends due webhook deliveries and retries failed ones with backoff (every minute with schedule:run)')]
    public function process(int $limit = 50): void
    {
        $counts = $this->outbox->process($limit);
        $this->console->writeln("{$counts['delivered']} delivered, {$counts['retried']} to retry later, {$counts['failed']} failed.");
    }

    /** The delivery log, newest first. */
    #[ConsoleCommand(name: 'webhooks:list', description: 'Lists recent webhook deliveries (--status=pending|delivered|failed)')]
    public function list(?string $status = null): ExitCode
    {
        if (null !== $status && ! in_array($status, ['pending', 'delivered', 'failed'], strict: true)) {
            $this->console->error("Unknown status: {$status}. Use pending, delivered or failed.");

            return ExitCode::INVALID;
        }

        $rows = $this->outbox->log($status);

        if ([] === $rows) {
            $this->console->writeln('No webhook deliveries.');
        }

        foreach ($rows as $row) {
            $error = null === $row['last_error'] ? '' : " {$row['last_error']}";
            $next = null === $row['next_attempt_at'] ? '' : ", next try {$row['next_attempt_at']} UTC";
            $this->console->keyValue("#{$row['id']} {$row['event']} {$row['url']}", "{$row['status']} ({$row['attempts']}/{$row['max_attempts']}{$next}){$error}");
        }

        return ExitCode::SUCCESS;
    }

    /** Queues one failed delivery (or all of them) again; webhooks:process sends them. */
    #[ConsoleCommand(name: 'webhooks:retry', description: 'Queues a failed webhook delivery (by id, or all failed ones) again')]
    public function retry(?int $id = null): void
    {
        $count = $this->outbox->retry($id);
        $this->console->success("{$count} failed deliveries queued again. They go out with the next webhooks:process.");
    }

    /** Deletes old delivered and failed deliveries. */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'webhooks:prune', description: 'Deletes delivered and failed webhook deliveries older than --days (30, daily with schedule:run)')]
    public function prune(int $days = 30): void
    {
        $this->console->writeln("{$this->outbox->prune($days)} old webhook deliveries deleted.");
    }
}
