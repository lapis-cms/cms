<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function dirname;
use function file_get_contents;
use function file_put_contents;
use function is_dir;
use function is_file;
use function Tempest\Support\Filesystem\create_directory;

/**
 * The Lapis skill for coding agents (resources/skills/lapis/SKILL.md, in the
 * open Agent Skills format): how a site is built, where the docs of the
 * installed version are, the pitfalls. Installed into .agents/skills/lapis/,
 * the folder agents share; copied into an agent's own skills folder too when
 * the project has that agent's folder and the agent does not read .agents/.
 */
final readonly class SkillCommands
{
    /** The skills folder agents share. */
    public const string TARGET = '.agents/skills/lapis/SKILL.md';

    /**
     * Agents that read only their own folder: their folder => where the copy goes.
     * Written only when the folder exists, i.e. the project uses that agent.
     */
    public const array COPIES = ['.claude' => '.claude/skills/lapis/SKILL.md'];

    /** Container-injected. */
    public function __construct(
        private Console $console,
        private Paths $paths,
    ) {}

    /** @param bool $force replace a skill that differs (an older version, or edited by hand) */
    #[ConsoleCommand(name: 'skill:install', description: 'Writes the Lapis skill for coding agents to .agents/skills/lapis (--force replaces a changed one)')]
    public function install(bool $force = false): ExitCode
    {
        $skill = (string) file_get_contents($this->paths->package('resources/skills/lapis/SKILL.md'));
        $code = $this->write(self::TARGET, $skill, $force);

        foreach (self::COPIES as $folder => $copy) {
            $used = is_dir($this->paths->root($folder));

            if (! $used) {
                continue;
            }

            $written = $this->write($copy, $skill, $force);
            $code = ExitCode::SUCCESS === $written ? $code : ExitCode::ERROR;
        }

        return $code;
    }

    /** Writes one copy (path relative to the site); refuses to replace a changed one without $force. */
    // @mago-expect lint:no-boolean-flag-parameter the --force flag of skill:install, handed on.
    private function write(string $relative, string $skill, bool $force): ExitCode
    {
        $target = $this->paths->root($relative);

        $installed = is_file($target);
        $current = $installed ? file_get_contents($target) : null;

        if (null !== $current) {
            if ($current === $skill) {
                $this->console->writeln("  {$relative} is up to date");

                return ExitCode::SUCCESS;
            }

            if (! $force) {
                $this->console->error(
                    "{$relative} differs from this version of Lapis (an update, or edited by hand). ./lapis skill:install --force replaces it; keep the site's own notes in AGENTS.md.",
                );

                return ExitCode::ERROR;
            }
        }

        create_directory(dirname($target), permissions: 0o775);

        file_put_contents($target, $skill);
        $this->console->success("{$relative} written");

        return ExitCode::SUCCESS;
    }
}
