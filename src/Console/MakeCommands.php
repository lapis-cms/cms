<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function basename;
use function file_put_contents;
use function in_array;
use function is_file;
use function preg_match;
use function str_replace;
use function Tempest\Support\Filesystem\create_directory_for_file;
use function ucfirst;
use function ucwords;

/** The scaffolding commands next to make:table: forms, pages, blocks and plugins. */
final readonly class MakeCommands
{
    /** A lowercase slug. */
    private const string SLUG = '/^[a-z][a-z0-9-]{0,40}$/';

    /** What <x-block type="…"> already means. */
    private const array BUILT_IN_BLOCKS = ['text', 'richtext', 'image', 'link', 'repeat'];

    /** The console and the site's folders. */
    public function __construct(
        private Console $console,
        private Paths $paths,
    ) {}

    /** Creates a form definition in forms/{name}.php. */
    #[ConsoleCommand(name: 'make:form', description: 'Creates a form definition in forms/{name}.php')]
    public function form(string $name): ExitCode
    {
        $label = self::label($name);

        return $this->create($name, "forms/{$name}.php", <<<PHP
        <?php

        declare(strict_types=1);

        use Lapis\\Forms\\Fields\\{Email, Text, Textarea};
        use Lapis\\Forms\\Form;

        // Other fields (Lapis\\Forms\\Fields): Tel, Url, Number, Date, Select, Radio, Checkbox.
        // In a page: <x-form name="{$name}" />
        return new Form(
            title: '{$label}',
            fields: [
                'name' => new Text('Name', required: true, autocomplete: 'name'),
                'email' => new Email('E-mail address', required: true),
                'message' => new Textarea('Message', required: true, max: 1000),
            ],
            submit: 'Send',
            successTitle: 'Thank you!',
            successText: 'We will get back to you soon.',
            // notify: ['office@example.com'],
        );

        PHP, "Embed it in a page with <x-form name=\"{$name}\" />.", self::SLUG, 'Use lowercase letters, digits and dashes (e.g. contact).');
    }

    /** Creates a page template in pages/{path}.php. */
    #[ConsoleCommand(name: 'make:page', description: 'Creates a page template in pages/{path}.php')]
    public function page(string $path): ExitCode
    {
        $segment = '[a-z0-9][a-z0-9-]*|\[(?:\.\.\.)?[a-z][a-z0-9_]*\]';
        $title = self::label(basename($path));

        return $this->create($path, "pages/{$path}.php", <<<HTML
        <x-layout>
            <x-block name="title" tag="h1">{$title}</x-block>
            <x-block name="body" type="richtext"><p>Write the page here.</p></x-block>
        </x-layout>

        HTML, 'Open it in the browser and edit the blocks in the editor.', "/^(?:{$segment})(?:\\/(?:{$segment})){0,5}\$/", 'Use lowercase letters, digits and dashes, / between folders, [slug] for a parameter (e.g. blog/[slug]).');
    }

    /** Creates a block type in app/Blocks/{Name}Block.php. */
    #[ConsoleCommand(name: 'make:block', description: 'Creates a custom block type in app/Blocks/{Name}Block.php')]
    public function block(string $name): ExitCode
    {
        if (in_array($name, self::BUILT_IN_BLOCKS, strict: true)) {
            $this->console->error("{$name} is a built-in block type. Choose another name.");

            return ExitCode::INVALID;
        }

        $class = self::pascal($name) . 'Block';
        $label = self::label($name);

        return $this->create($name, "app/Blocks/{$class}.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace App\\Blocks;

        use Lapis\\Plugins\\BlockType;
        use Lapis\\Plugins\\Extend;
        use Lapis\\Plugins\\Plugin;
        use Override;

        use function htmlspecialchars;

        /** A custom block type. In a template: <x-block type="{$name}" name="…">Placeholder</x-block> */
        final class {$class} implements Plugin
        {
            #[Override]
            public function name(): string
            {
                return '{$name}-block';
            }

            #[Override]
            public function title(): string
            {
                return '{$label} block';
            }

            #[Override]
            public function register(Extend \$lapis): void
            {
                \$lapis->blockType('{$name}', new BlockType(
                    render: static fn (mixed \$value, array \$attributes): string => htmlspecialchars((string) \$value),
                    label: '{$label}',
                    // fields: new \\Lapis\\Settings\\Fields\\Text('{$label}'),
                ));
            }
        }

        PHP, "Use it in a template: <x-block type=\"{$name}\" name=\"…\">Placeholder</x-block>", self::SLUG, 'Use lowercase letters, digits and dashes (e.g. testimonial).');
    }

    /** Creates a plugin class in app/Plugins/{Name}Plugin.php. */
    #[ConsoleCommand(name: 'make:plugin', description: 'Creates a plugin class in app/Plugins/{Name}Plugin.php')]
    public function plugin(string $name): ExitCode
    {
        $class = self::pascal($name) . 'Plugin';
        $label = self::label($name);

        return $this->create($name, "app/Plugins/{$class}.php", <<<PHP
        <?php

        declare(strict_types=1);

        namespace App\\Plugins;

        use Lapis\\Plugins\\Extend;
        use Lapis\\Plugins\\Plugin;
        use Override;

        final class {$class} implements Plugin
        {
            #[Override]
            public function name(): string
            {
                return '{$name}';
            }

            #[Override]
            public function title(): string
            {
                return '{$label}';
            }

            #[Override]
            public function register(Extend \$lapis): void
            {
                // One call each: \$lapis->settings([...]), blockType(...), middleware(...), editorScript(...).
            }
        }

        PHP, 'Lapis finds it by itself (see ./lapis plugins). To share it, move it into a Composer package.', self::SLUG, 'Use lowercase letters, digits and dashes (e.g. opening-hours).');
    }

    // @mago-expect lint:excessive-parameter-list the shared tail of the four commands: what to write, where, and how to refuse.
    /** Validates $name, refuses to overwrite, writes $contents to $relative in the site's root. */
    private function create(string $name, string $relative, string $contents, string $next, string $pattern, string $hint): ExitCode
    {
        $matched = 1 === preg_match($pattern, $name);

        if (! $matched) {
            $this->console->error($hint);

            return ExitCode::INVALID;
        }

        $file = $this->paths->root($relative);

        $exists = is_file($file);

        if ($exists) {
            $this->console->error("Already exists: {$relative}");

            return ExitCode::INVALID;
        }

        create_directory_for_file($file, permissions: 0o775);
        file_put_contents($file, $contents);

        $this->console->success("Created {$relative}. {$next}");

        return ExitCode::SUCCESS;
    }

    /** my-block => MyBlock. */
    private static function pascal(string $slug): string
    {
        return str_replace(search: ' ', replace: '', subject: ucwords(self::spaced($slug)));
    }

    /** my-block => My block. */
    private static function label(string $slug): string
    {
        return ucfirst(self::spaced($slug));
    }

    /** my-block => my block. */
    private static function spaced(string $slug): string
    {
        return str_replace(search: '-', replace: ' ', subject: $slug);
    }
}
