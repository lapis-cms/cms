<?php

declare(strict_types=1);

namespace Lapis\Console;

use InvalidArgumentException;
use Lapis\Forms\GdprService;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function count;
use function file_put_contents;
use function mb_strtolower;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function trim;

final readonly class GdprCommands
{
    /** The console and the GDPR service. */
    public function __construct(
        private Console $console,
        private GdprService $gdpr,
    ) {}

    /** Lists all form submissions matching an e-mail address across every form. */
    #[ConsoleCommand(name: 'gdpr:find', description: 'Lists form submissions matching an e-mail address across all forms')]
    public function find(string $email): ExitCode
    {
        try {
            $matches = $this->gdpr->findByEmail($email);
        } catch (InvalidArgumentException $e) {
            $this->console->error($e->getMessage());

            return ExitCode::INVALID;
        }

        if ([] === $matches) {
            $this->console->writeln("No form submissions found for {$email}.");

            return ExitCode::SUCCESS;
        }

        $count = count($matches);
        $this->console->writeln("Found {$count} submission(s):");

        foreach ($matches as $item) {
            $this->console->keyValue("#{$item['id']} [{$item['form']}]", $item['created_at']);
        }

        return ExitCode::SUCCESS;
    }

    /** Exports all matching form submissions as JSON or CSV, to stdout or --output=path. */
    #[ConsoleCommand(name: 'gdpr:export', description: 'Exports form submissions for an e-mail address as JSON or CSV (--format=json|csv, --output=path)')]
    public function export(
        string $email,
        string $format = 'json',
        ?string $output = null,
    ): ExitCode {
        $format = mb_strtolower(trim($format));

        try {
            $content = $this->gdpr->exportByEmail($email, $format);
        } catch (InvalidArgumentException $e) {
            $this->console->error($e->getMessage());

            return ExitCode::INVALID;
        }

        $target = null === $output ? '' : trim($output);

        if ('' !== $target) {
            create_directory_for_file($target, permissions: 0o775);
            file_put_contents($target, $content);
            $this->console->success("Exported GDPR data to {$target}.");

            return ExitCode::SUCCESS;
        }

        $this->console->write($content);

        return ExitCode::SUCCESS;
    }

    /** Permanently erases all form submissions matching an e-mail address and logs the erasure. */
    #[ConsoleCommand(name: 'gdpr:delete', description: 'Permanently erases all form submissions matching an e-mail address (--force)')]
    public function delete(string $email, bool $force = false): ExitCode
    {
        try {
            $matches = $this->gdpr->findByEmail($email);
        } catch (InvalidArgumentException $e) {
            $this->console->error($e->getMessage());

            return ExitCode::INVALID;
        }

        if ([] === $matches) {
            $this->console->writeln("No form submissions found for {$email}.");

            return ExitCode::SUCCESS;
        }

        $count = count($matches);
        $confirmed = $force || $this->console->confirm("Permanently erase {$count} submission(s) for {$email}?", default: false);

        if (! $confirmed) {
            $this->console->writeln('Cancelled.');

            return ExitCode::SUCCESS;
        }

        try {
            $result = $this->gdpr->eraseByEmail($email);
        } catch (InvalidArgumentException $e) {
            $this->console->error($e->getMessage());

            return ExitCode::INVALID;
        }

        $this->console->success("Erased {$result['deleted']} submission(s).");

        return ExitCode::SUCCESS;
    }
}
