<?php

declare(strict_types=1);

namespace Lapis\Console;

use InvalidArgumentException;
use Lapis\Content\PageRepository;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;
use Tempest\Console\Schedule;
use Tempest\Console\Scheduler\Every;

/** Page maintenance commands. */
final readonly class PageCommands
{
    /** The console and the page repository. */
    public function __construct(
        private Console $console,
        private PageRepository $pages,
    ) {}

    /** Permanently deletes trashed pages older than --days (default 30, daily with schedule:run). */
    #[Schedule(Every::DAY)]
    #[ConsoleCommand(name: 'pages:prune-trash', description: 'Permanently deletes trashed pages older than --days (default 30, daily with schedule:run)')]
    public function pruneTrash(int $days = 30): ExitCode
    {
        try {
            $count = $this->pages->pruneTrash($days);
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        $this->console->writeln("{$count} trashed pages permanently deleted (older than {$days} days).");

        return ExitCode::SUCCESS;
    }
}
