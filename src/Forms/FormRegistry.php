<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Paths;
use Lapis\SiteCodeWasInvalid;
use Lapis\Support\Files;
use Lapis\Support\SiteFile;
use Tempest\Container\Singleton;

use function array_key_exists;
use function basename;
use function is_file;
use function preg_match;

/** The forms of the site: forms/{name}.php files returning a Form. */
#[Singleton]
final class FormRegistry
{
    /** @var array<string, Form|null> */
    private array $loaded = [];

    /** The site's folders. */
    public function __construct(
        private readonly Paths $paths,
    ) {}

    /** The form of forms/{$name}.php (read once), or null when there is none. */
    public function get(string $name): ?Form
    {
        $matched = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name);

        if (! $matched) {
            return null;
        }

        if (array_key_exists($name, $this->loaded)) {
            return $this->loaded[$name];
        }

        $file = $this->paths->root('forms', "{$name}.php");
        $isFile = is_file($file);

        if (! $isFile) {
            return $this->loaded[$name] = null;
        }

        /** @var mixed $form */
        $form = SiteFile::run($file);

        if (! $form instanceof Form) {
            throw new SiteCodeWasInvalid("forms/{$name}.php must return " . Form::class);
        }

        $form->name = $name;

        return $this->loaded[$name] = $form;
    }

    /**
     * Every form of forms/.
     *
     * @return array<string, Form>
     */
    public function all(): array
    {
        $forms = [];

        foreach (Files::glob($this->paths->root('forms', '*.php')) as $file) {
            $name = basename($file, suffix: '.php');
            $form = $this->get($name);

            if (null !== $form) {
                $forms[$name] = $form;
            }
        }

        return $forms;
    }
}
