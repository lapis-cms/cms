<?php

declare(strict_types=1);

namespace Lapis\Console;

use InvalidArgumentException;
use Lapis\Export\StaticExporter;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function count;

/**
 * `./lapis export` writes the public site as static files. Guide: docs/deploy.md.
 */
final readonly class ExportCommands
{
    /** The console and the exporter. */
    public function __construct(
        private Console $console,
        private StaticExporter $exporter,
    ) {}

    /** Exports the public site to static HTML files. */
    #[ConsoleCommand(name: 'export', description: 'Exports the public site to static HTML files')]
    public function export(?string $output = null, ?string $baseUrl = null, bool $clean = false): ExitCode
    {
        try {
            $result = $this->exporter->export($output, $baseUrl, $clean);
        } catch (InvalidArgumentException $error) {
            $this->console->error($error->getMessage());

            return ExitCode::INVALID;
        }

        $this->console->writeln("  pages:  {$result['pages']}");
        $this->console->writeln("  assets: {$result['assets']}");

        foreach ($result['skipped'] as $skip) {
            $this->console->writeln("  skipped {$skip['path']}: {$skip['reason']}");
        }

        $this->console->success('Exported to ' . $result['output'] . (count($result['skipped']) > 0 ? ' (' . count($result['skipped']) . ' skipped).' : '.'));

        return ExitCode::SUCCESS;
    }
}
