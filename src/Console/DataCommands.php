<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Data\DataSchema;
use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function array_filter;
use function array_map;
use function count;
use function file_put_contents;
use function implode;
use function is_file;
use function preg_match;
use function str_replace;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function ucfirst;

final readonly class DataCommands
{
    /** The console, the data schema and the site's folders. */
    public function __construct(
        private Console $console,
        private DataSchema $schema,
        private Paths $paths,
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

    /** @param array{table: string, column?: string, ...} $change */
    private static function target(array $change): string
    {
        $column = $change['column'] ?? null;

        return $change['table'] . (null === $column ? '' : ".{$column}");
    }
}
