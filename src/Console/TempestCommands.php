<?php

declare(strict_types=1);

namespace Lapis\Console;

use Tempest\Console\Actions\RenderConsoleCommand;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ConsoleConfig;

use function array_keys;
use function array_map;
use function array_splice;
use function in_array;
use function ksort;
use function max;
use function str_starts_with;

/**
 * Tempest's own commands under one subcommand, so `./lapis` lists only what
 * a Lapis site needs (Lapis, the site's app/ and plugins):
 *
 *   ./lapis tempest                   lists Tempest's commands
 *   ./lapis tempest migrate:down      runs one (arguments and options pass through)
 *
 * They are hidden, not removed: `./lapis migrate:down` still works, and
 * `./lapis --all` lists everything.
 */
final readonly class TempestCommands
{
    /**
     * Tempest commands a Lapis site uses directly; they stay in the overview.
     * Not migrate:down: it rolls back every migration, the plugins' tables too.
     */
    public const array VISIBLE = ['schedule:run', 'migrate:up', 'migrate:validate', 'migrate:rehash'];

    /** The console, and its configuration with every command. */
    public function __construct(
        private Console $console,
        private ConsoleConfig $config,
    ) {}

    /** Lists Tempest's own commands. */
    #[ConsoleCommand(name: 'tempest', description: "Tempest's own commands: ./lapis tempest <command> runs one")]
    public function __invoke(): void
    {
        $commands = [];

        foreach ($this->config->commands as $key => $command) {
            // Not aliases, and not Tempest's internal ones (_complete).
            $listed = $key === $command->getName() && self::isTempest($command) && ! str_starts_with($key, '_');

            if (! $listed) {
                continue;
            }

            $commands[$command->getName()] = $command;
        }

        ksort($commands);

        $width = max(10, ...array_map(mb_strlen(...), array_keys($commands))) + 4;
        $this->console->writeln('Tempest commands. Run one with <em>./lapis tempest <command></em> (or by its own name).');
        $this->console->writeln();

        foreach ($commands as $command) {
            new RenderConsoleCommand($this->console, $width)($command);
        }
    }

    /** Hides Tempest's commands from the overview (called on boot). */
    public static function hide(ConsoleConfig $config): void
    {
        foreach ($config->commands as $key => $command) {
            $hide = ! $command->hidden && self::isTempest($command) && ! in_array($command->getName(), self::VISIBLE, strict: true);

            if (! $hide) {
                continue;
            }

            $config->commands[$key] = new ConsoleCommand(
                name: $command->getName(),
                description: $command->description,
                aliases: $command->aliases,
                help: $command->help,
                middleware: $command->middleware,
                hidden: true,
                complete: $command->complete,
                allowDynamicArguments: $command->allowDynamicArguments,
            )->setHandler($command->handler);
        }
    }

    /**
     * `./lapis tempest migrate:down --x` → `./lapis migrate:down --x`, before
     * Tempest reads the command line (so every argument and option passes through).
     *
     * @param list<string> $argv
     * @return list<string>
     */
    public static function arguments(array $argv): array
    {
        if (($argv[1] ?? null) === 'tempest' && ! str_starts_with($argv[2] ?? '-', '-')) {
            array_splice($argv, offset: 1, length: 1);
        }

        return $argv;
    }

    /** Whether a command is Tempest's own (its handler is in the Tempest namespace). */
    private static function isTempest(ConsoleCommand $command): bool
    {
        return str_starts_with($command->handler->getDeclaringClass()->getName(), 'Tempest\\');
    }
}
