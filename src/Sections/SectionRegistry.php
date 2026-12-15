<?php

declare(strict_types=1);

namespace Lapis\Sections;

use Lapis\Paths;
use Lapis\SiteCodeWasInvalid;
use Lapis\Support\Files;
use Lapis\Support\Value;
use Lapis\View\PageTemplate;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Tempest\View\GenericView;
use Tempest\View\Renderers\TempestViewRenderer;

use function array_key_exists;
use function basename;
use function in_array;
use function is_array;
use function is_file;
use function is_iterable;
use function preg_match;
use function str_replace;
use function substr;
use function ucfirst;

/**
 * The site's section types: components/sections/x-{name}.view.php files, each a
 * view component (<x-{name} /> on any page) whose setup block may set $section to
 * its Section. Used by <x-sections>.
 */
#[Singleton]
final class SectionRegistry
{
    /** @var array<string, Section> */
    private array $loaded = [];

    /** The site's folders, the setup blocks' runner, and the container the renderers come from. */
    public function __construct(
        private readonly Paths $paths,
        private readonly PageTemplate $templates,
        private readonly Container $container,
    ) {}

    /**
     * The section types by name, sorted; a file whose name is no slug is none.
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];

        foreach (Files::glob($this->paths->components('sections', 'x-*.view.php')) as $file) {
            $name = substr(basename($file, suffix: '.view.php'), offset: 2);
            $matched = 1 === preg_match(Section::NAME, $name);

            if ($matched) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The types of :allow="['hero', 'text']" that exist, in its order; without it (null) every type.
     *
     * @return list<string>
     */
    public function allowed(mixed $allow): array
    {
        $allowed = [];

        /** @var mixed $type */
        foreach (is_iterable($allow) ? $allow : $this->names() as $type) {
            $type = Value::text($type);
            $exists = $this->has($type);

            if ($exists && ! in_array($type, $allowed, strict: true)) {
                $allowed[] = $type;
            }
        }

        return $allowed;
    }

    /** Whether there is a section type by that name (components/sections/x-{$name}.view.php). */
    public function has(string $name): bool
    {
        $matched = 1 === preg_match(Section::NAME, $name);

        return $matched && is_file($this->file($name));
    }

    /**
     * The section type (read once), or null when there is none. Its setup block
     * sets $section to its Section, or not: then it is labelled from its name.
     *
     * @param array<string, mixed> $data the view data the setup block runs with
     */
    public function get(string $name, array $data = []): ?Section
    {
        if (array_key_exists($name, $this->loaded)) {
            return $this->loaded[$name];
        }

        $exists = $this->has($name);

        if (! $exists) {
            return null;
        }

        /** @var mixed $returned */
        [, $returned] = $this->templates->run($this->file($name), $data);

        // A setup block without a return gives its variables (an array); a return would cut <x-{$name} /> short.
        if (null !== $returned && ! is_array($returned)) {
            throw new SiteCodeWasInvalid("The setup block of components/sections/x-{$name}.view.php must not return; set \$section = new " . Section::class . '(…) instead');
        }

        /** @var mixed $section */
        $section = $returned['section'] ?? null;
        $section = $section instanceof Section ? $section : new Section(self::label($name));
        $section->name = $name;

        return $this->loaded[$name] = $section;
    }

    /**
     * The HTML of a section type's template, rendered with the view data as a page file is.
     *
     * @param array<string, mixed> $data
     */
    public function render(string $name, array $data): string
    {
        [$template, $vars] = $this->templates->prepare($this->file($name), $data);

        // A renderer of its own, as Tempest's <x-component> does: one rendering inside another
        // would reset the page renderer's current view, and the components after the list lose its data.
        return $this->container->get(TempestViewRenderer::class)->render(new GenericView($template, [...$vars, ...$data]));
    }

    /** The file of a section type. */
    private function file(string $name): string
    {
        return $this->paths->components('sections', "x-{$name}.view.php");
    }

    /**
     * The label of a section type without a Section: call-to-action → "Call to action".
     *
     * @pure
     */
    private static function label(string $name): string
    {
        return ucfirst(str_replace(['-', '_'], replace: ' ', subject: $name));
    }
}
