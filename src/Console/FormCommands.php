<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Forms\FormRegistry;
use Lapis\Forms\Submissions;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

final readonly class FormCommands
{
    /** The console and the forms with their submissions. */
    public function __construct(
        private Console $console,
        private FormRegistry $forms,
        private Submissions $submissions,
    ) {}

    /** Deletes each form's submissions older than its retentionDays. */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'forms:prune', description: 'Deletes form submissions older than each form\'s retention (daily with schedule:run)')]
    public function prune(): void
    {
        foreach ($this->forms->all() as $name => $form) {
            $count = $this->submissions->prune($name, $form->retentionDays);
            $this->console->keyValue($name, "{$count} old submissions deleted (kept for {$form->retentionDays} days)");
        }
    }
}
