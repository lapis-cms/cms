<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Database\Db;
use Lapis\Database\Migrations\LapisMigrations;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function array_column;
use function array_diff;
use function array_map;
use function count;
use function in_array;

/**
 * The migrations of Lapis, the plugins and the site (app/), all Tempest
 * migrations. They run on boot; Tempest's migrate:up, migrate:validate and
 * migrate:rehash are in `./lapis` too, migrate:down (every migration back)
 * stays under `./lapis tempest`.
 */
final readonly class MigrateCommands
{
    /** The console, the migrations and the database whose migrations table says what has run. */
    public function __construct(
        private Console $console,
        private LapisMigrations $migrations,
        private Db $db,
    ) {}

    /** Every migration with its state; recorded ones whose file is gone too. */
    #[ConsoleCommand(name: 'migrate:status', description: "Lists the migrations (Lapis's, the plugins', the site's) and whether each has run")]
    public function status(): ExitCode
    {
        $known = $this->migrations->names();
        $done = array_map(strval(...), array_column($this->db->all('SELECT name FROM migrations'), 'name'));

        foreach ($known as $name) {
            $this->console->keyValue($name, in_array($name, $done, strict: true) ? '<style="fg-green">done</style>' : '<style="fg-yellow">pending</style>');
        }

        // Recorded, but no longer here (a removed plugin, a renamed file): migrate:rehash forgets them.
        foreach (array_diff($done, $known) as $name) {
            $this->console->keyValue($name, '<style="fg-red">recorded, file missing</style>');
        }

        $pending = count(array_diff($known, $done));
        $pending > 0
            ? $this->console->info("{$pending} pending: they run on the next request, or now with ./lapis migrate:up")
            : $this->console->success('Every migration has run.');

        return ExitCode::SUCCESS;
    }
}
