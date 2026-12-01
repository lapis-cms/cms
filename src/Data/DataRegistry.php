<?php

declare(strict_types=1);

namespace Lapis\Data;

use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
use Lapis\SiteCodeWasInvalid;
use Lapis\Support\Files;
use Lapis\Support\SiteFile;
use Tempest\Container\Singleton;

use function basename;
use function filemtime;
use function filesize;
use function hash;
use function implode;
use function preg_match;
use function serialize;

/** The data tables: the site's data/{name}.php files (each returns a Table) and the plugins' tables. */
#[Singleton]
final class DataRegistry
{
    /** @var array<string, Table>|null */
    private ?array $tables = null;

    /** The site's folders, and the plugins (their tables come first). */
    public function __construct(
        private readonly Paths $paths,
        private readonly ?PluginRegistry $plugins = null,
    ) {}

    /**
     * Every table: the plugins', then the site's data/*.php (read once).
     *
     * @return array<string, Table>
     */
    public function all(): array
    {
        if (null !== $this->tables) {
            return $this->tables;
        }

        $tables = [];

        // Plugin tables first: a site file with the same name replaces one.
        foreach ($this->plugins->tables ?? [] as $name => ['table' => $table]) {
            $table->name = $name;
            $tables[$name] = $table;
        }

        foreach ($this->files() as $name => $file) {
            /** @var mixed $table */
            $table = SiteFile::run($file);

            if (! $table instanceof Table) {
                throw new SiteCodeWasInvalid("data/{$name}.php must return " . Table::class);
            }

            $table->name = $name;
            $tables[$name] = $table;
        }

        return $this->tables = $tables;
    }

    /** A table by name, or null. */
    public function get(string $name): ?Table
    {
        return $this->all()[$name] ?? null;
    }

    /** A fingerprint of the definitions: when it changes, the schema is checked. */
    public function fingerprint(): string
    {
        $parts = [];

        foreach ($this->files() as $name => $file) {
            $parts[] = $name . ':' . (int) filemtime($file) . ':' . (int) filesize($file);
        }

        foreach ($this->plugins->tables ?? [] as $name => ['table' => $table, 'plugin' => $plugin]) {
            $parts[] = "{$plugin}/{$name}:" . hash('xxh128', serialize([$table->schema(), $table->documents]));
        }

        return hash('xxh128', implode('|', $parts));
    }

    /** @return array<string, string> name => file */
    private function files(): array
    {
        $files = [];

        foreach (Files::glob($this->paths->root('data', '*.php')) as $file) {
            $name = basename($file, suffix: '.php');
            $matched = 1 === preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name);

            if ($matched) {
                $files[$name] = $file;
            }
        }

        return $files;
    }
}
