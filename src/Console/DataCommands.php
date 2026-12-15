<?php

declare(strict_types=1);

namespace Lapis\Console;

use InvalidArgumentException;
use Lapis\Data\DataRegistry;
use Lapis\Data\DataSchema;
use Lapis\Data\Records;
use Lapis\Database\Db;
use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function array_filter;
use function array_keys;
use function array_map;
use function count;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function implode;
use function is_file;
use function preg_match;
use function sprintf;
use function str_replace;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function ucfirst;

use const STDOUT;

// @mago-expect lint:cyclomatic-complexity,kan-defect the data commands: schema status and migration, table scaffolding, CSV export and import.
final readonly class DataCommands
{
    /** The console, the data schema and the site's folders. */
    public function __construct(
        private Console $console,
        private DataSchema $schema,
        private Paths $paths,
        private DataRegistry $registry,
        private Db $db,
    ) {}

    /** Shows how the data tables differ from their definitions in data/*.php. */
    #[ConsoleCommand(name: 'data:status', description: 'Shows how the data tables differ from their definitions in data/*.php')]
    public function status(): ExitCode
    {
        $plan = $this->schema->plan();

        if ([] === $plan) {
            $this->console->success('The data tables match their definitions.');

            return ExitCode::SUCCESS;
        }

        foreach ($plan as $change) {
            $this->console->keyValue(
                self::target($change),
                $change['change'] . ($change['destructive'] ? ' (data loss: only with --force)' : ''),
            );
        }

        return ExitCode::SUCCESS;
    }

    /** Applies data/*.php to the database; --force also drops columns and tables (data loss). */
    #[ConsoleCommand(name: 'data:migrate', description: 'Applies data/*.php to the database; --force also drops columns and tables (data loss)')]
    // @mago-expect lint:no-boolean-flag-parameter a console flag: Tempest hands it over as a bool parameter.
    public function migrate(bool $force = false): ExitCode
    {
        $destructive = array_filter(
            $this->schema->plan(),
            /** @param array{destructive: bool, ...} $c */
            static fn (array $c): bool => $c['destructive'],
        );

        if ($force && [] !== $destructive) {
            $this->console->warning('To be dropped: ' . implode(', ', array_map(self::target(...), $destructive)) . '. Make a backup first: ./lapis backup');
        }

        $applied = $this->schema->apply($force);

        foreach ($applied as $change) {
            $this->console->writeln('  ' . self::target($change) . ': ' . $change['change']);
        }

        if (! $force && [] !== $destructive) {
            $this->console->info(count($destructive) . ' drops pending (columns or tables): ./lapis data:migrate --force');
        }

        $this->console->success([] === $applied ? 'Nothing to do.' : count($applied) . ' changes applied.');

        return ExitCode::SUCCESS;
    }

    /** Writes a table as CSV (UTF-8, semicolons, re-importable) to a file or to the screen. */
    #[ConsoleCommand(name: 'data:export', description: 'Exports a data table as CSV (--output=file, else printed)')]
    public function export(string $table, ?string $output = null): ExitCode
    {
        $records = $this->records($table);

        if (null === $records) {
            return ExitCode::INVALID;
        }

        $csv = $records->exportCsv();

        if (null === $output) {
            fwrite(STDOUT, $csv);

            return ExitCode::SUCCESS;
        }

        create_directory_for_file($output, permissions: 0o775);
        file_put_contents($output, $csv);
        $this->console->success("{$table} exported to {$output}.");

        return ExitCode::SUCCESS;
    }

    /** Adds the rows of a CSV file (first row: column names); all or nothing, --dry-run only checks. */
    #[ConsoleCommand(name: 'data:import', description: 'Imports a CSV file into a data table, all or nothing (--dry-run: only check)')]
    // @mago-expect lint:no-boolean-flag-parameter a console flag: Tempest hands it over as a bool parameter.
    public function import(string $table, string $file, bool $dryRun = false): ExitCode
    {
        $records = $this->records($table);

        if (null === $records) {
            return ExitCode::INVALID;
        }

        $readable = is_file($file);
        $csv = $readable ? file_get_contents($file) : false;

        if (false === $csv) {
            $this->console->error("Cannot read {$file}.");

            return ExitCode::INVALID;
        }

        try {
            $result = $records->importCsv($csv, $dryRun);
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        if ([] !== $result['ignored']) {
            $this->console->warning('Unknown columns ignored: ' . implode(', ', $result['ignored']));
        }

        foreach ($result['errors'] as $error) {
            $this->console->error(sprintf(
                'Row %d: %s',
                $error['row'],
                implode('; ', array_map(static fn (string $c, string $m): string => "{$c}: {$m}", array_keys($error['errors']), $error['errors'])),
            ));
        }

        if ([] !== $result['errors']) {
            $this->console->error('Nothing imported: fix the rows above and try again.');

            return ExitCode::ERROR;
        }

        $this->console->success($dryRun ? "{$result['imported']} rows are valid (dry run, nothing stored)." : "{$result['imported']} rows imported.");

        return ExitCode::SUCCESS;
    }

    /** Creates a data table definition in data/{name}.php. */
    #[ConsoleCommand(name: 'make:table', description: 'Creates a data table definition in data/{name}.php')]
    public function make(string $name): ExitCode
    {
        $matched = 1 === preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name);

        if (! $matched) {
            $this->console->error('Use lowercase letters, digits and dashes (e.g. products).');

            return ExitCode::INVALID;
        }

        $file = $this->paths->root('data', "{$name}.php");

        $isFile = is_file($file);

        if ($isFile) {
            $this->console->error("Already exists: data/{$name}.php");

            return ExitCode::INVALID;
        }

        create_directory_for_file($file, permissions: 0o775);
        $label = ucfirst(str_replace('-', replace: ' ', subject: $name));
        file_put_contents($file, <<<PHP
        <?php

        use Lapis\\Data\\Columns\\{RichText, Slug, Text, Toggle};
        use Lapis\\Data\\Table;

        // Column types (Lapis\\Data\\Columns): Text, Textarea, RichText, Slug, Integer, Decimal,
        // Toggle, Date, DateTime, Select, Image, Url, Email.
        // In templates: \$cms->data('{$name}')->where(…)->orderBy(…)->get()
        return new Table(
            label: '{$label}',
            columns: [
                'name' => new Text('Name', required: true),
                'slug' => new Slug(from: 'name'),
                'description' => new RichText('Description'),
                'visible' => new Toggle('Visible', default: true, index: true),
            ],
            title: 'name',
        );

        PHP);

        $this->console->success("Created data/{$name}.php. The table is created on the next request (or by ./lapis data:migrate).");

        return ExitCode::SUCCESS;
    }

    /** The records of a table, null (and an error shown) for an unknown one. */
    private function records(string $table): ?Records
    {
        $definition = $this->registry->get($table);

        if (null === $definition) {
            $this->console->error("No such data table: {$table}");

            return null;
        }

        return new Records($definition, $this->db);
    }

    /** @param array{table: string, column?: string, ...} $change */
    private static function target(array $change): string
    {
        $column = $change['column'] ?? null;

        return $change['table'] . (null === $column ? '' : ".{$column}");
    }
}
