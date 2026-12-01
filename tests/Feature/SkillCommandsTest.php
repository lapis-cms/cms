<?php

declare(strict_types=1);

namespace Lapis\Tests\Feature;

use Lapis\Console\SkillCommands;
use Lapis\Tests\TestCase;
use PHPUnit\Framework\Attributes\Test;

use function array_unique;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function preg_match_all;

/** These write the site's .agents/ folder, so they run on a copy of the fixture site. */
final class SkillCommandsTest extends TestCase
{
    /** The test works on a copy of the site. */
    protected bool $copySite = true;

    /** skill:install writes the Lapis skill. */
    #[Test]
    public function installWritesTheSkill(): void
    {
        $this->console->call('skill:install')->assertSuccess()->assertContains('written');

        $skill = (string) file_get_contents($this->paths->root(SkillCommands::TARGET));
        self::assertStringStartsWith("---\nname: lapis\n", $skill);
        self::assertSame(file_get_contents($this->paths->package('resources/skills/lapis/SKILL.md')), $skill);

        $this->console->call('skill:install')->assertSuccess()->assertContains('up to date');
    }

    /** skill:install also writes it for agents whose folder exists. */
    #[Test]
    public function installCopiesItForAgentsWithTheirOwnFolder(): void
    {
        $this->console->call('skill:install')->assertSuccess();
        self::assertFileDoesNotExist($this->paths->root('.claude/skills/lapis/SKILL.md'));

        mkdir($this->paths->root('.claude'));
        $this->console->call('skill:install')->assertSuccess()->assertContains('.claude/skills/lapis/SKILL.md written');
        self::assertFileEquals($this->paths->root(SkillCommands::TARGET), $this->paths->root('.claude/skills/lapis/SKILL.md'));
    }

    /** skill:install keeps an edited skill unless --force. */
    #[Test]
    public function installKeepsAChangedSkillWithoutForce(): void
    {
        $this->console->call('skill:install')->assertSuccess();
        $target = $this->paths->root(SkillCommands::TARGET);
        file_put_contents($target, data: 'my notes');

        $this->console->call('skill:install')->assertError()->assertContains('--force');
        self::assertSame('my notes', file_get_contents($target));

        $this->console->call('skill:install --force')->assertSuccess();
        self::assertStringStartsWith("---\nname: lapis\n", (string) file_get_contents($target));
    }

    /** Every docs link in the skill points to a file. */
    #[Test]
    public function theSkillPointsToDocsThatExist(): void
    {
        $skill = (string) file_get_contents($this->paths->package('resources/skills/lapis/SKILL.md'));
        preg_match_all('/`([a-z0-9-]+\.md)`/', $skill, $docs);

        self::assertNotEmpty($docs[1]);

        foreach (array_unique($docs[1]) as $doc) {
            self::assertFileExists($this->paths->package("docs/{$doc}"), "SKILL.md names docs/{$doc}");
        }
    }
}
