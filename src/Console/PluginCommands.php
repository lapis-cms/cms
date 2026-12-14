<?php

declare(strict_types=1);

namespace Lapis\Console;

use Composer\InstalledVersions;
use Lapis\Plugins\PluginRegistry;
use ReflectionClass;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;

use function array_filter;
use function array_keys;
use function array_map;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function realpath;
use function str_starts_with;
use function strlen;

final readonly class PluginCommands
{
    /** The console and the plugins. */
    public function __construct(
        private Console $console,
        private PluginRegistry $plugins,
    ) {}

    /** Lists installed Lapis plugins and what they add. */
    #[ConsoleCommand(name: 'plugins', description: 'Lists installed Lapis plugins and what they add')]
    public function list(): void
    {
        if ([] === $this->plugins->plugins && [] === $this->plugins->disabled) {
            $this->console->writeln('No plugins installed. A plugin is a composer package that requires lapis/cms.');

            return;
        }

        foreach ($this->plugins->plugins as $name => $plugin) {
            $this->console->keyValue("{$name}  ({$plugin->title()})", self::version($plugin) . ' · enabled');
        }

        foreach ($this->plugins->disabled as $name => $plugin) {
            $this->console->keyValue("{$name}  ({$plugin->title()})", self::version($plugin) . " · disabled (lapis.config.php: plugins: ['{$name}' => false])");
        }

        $added = array_filter([
            'block types' => implode(', ', array_keys($this->plugins->blockTypes)),
            'settings' => implode(', ', array_keys($this->plugins->settings)),
            'page types' => implode(', ', array_keys($this->plugins->pageTypes)),
            'panels' => implode(', ', array_keys($this->plugins->panels)),
            'middleware' => [] === $this->plugins->middleware ? '' : count($this->plugins->middleware),
            'editor modules' => implode(', ', array_merge(
                [],
                ...array_values(array_map(
                    /**
                     * @param array<string, string> $scripts
                     * @return list<string>
                     */
                    static fn (array $scripts): array => array_keys($scripts),
                    $this->plugins->editorScripts,
                )),
            )),
        ]);

        if ([] !== $added) {
            $this->console->writeln();

            foreach ($added as $label => $value) {
                $this->console->keyValue($label, (string) $value);
            }
        }
    }

    /** The version of the Composer package a plugin's class is in, '' for one of the site. */
    private static function version(object $plugin): string
    {
        $file = (string) realpath((string) new ReflectionClass($plugin)->getFileName());
        $best = null;
        $bestLength = 0;

        // The deepest install path wins: a plugin may live inside another package's folder.
        foreach (InstalledVersions::getInstalledPackages() as $package) {
            $path = InstalledVersions::getInstallPath($package);
            $real = null === $path ? false : realpath($path);

            if (false !== $real && str_starts_with($file, "{$real}/") && strlen($real) > $bestLength) {
                [$best, $bestLength] = [$package, strlen($real)];
            }
        }

        if (null !== $best) {
            return $best . ' ' . (InstalledVersions::getPrettyVersion($best) ?? '?');
        }

        return 'local';
    }
}
