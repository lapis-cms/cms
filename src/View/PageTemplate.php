<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Paths;
use Lapis\Support\Files;
use Lapis\Support\SiteFile;
use Lapis\Support\Value;
use PhpToken;
use Tempest\Container\Singleton;

use function array_keys;
use function array_slice;
use function array_values;
use function file_get_contents;
use function hash;
use function implode;
use function is_file;
use function str_repeat;
use function strlen;
use function substr;
use function substr_count;
use function trim;

use const T_CLOSE_TAG;
use const T_INLINE_HTML;
use const T_OPEN_TAG;
use const T_USE;

/**
 * Page files may start with a PHP "setup" block:
 *
 *   <?php
 *   $posts = $cms->pages(under: 'blog', limit: 3);
 *   ?>
 *   <x-layout> … {{ count($posts) }} … </x-layout>
 *
 * Tempest views render slot content inside the component's scope, so plain
 * local variables would not reach `<x-layout>`'s slot. Lapis runs the setup
 * block first and passes the variables it defines to the view as data.
 * Both parts are written to storage/cache/pages-src keeping line numbers.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect PhpToken scanning for the setup block and top-level use statements.
final readonly class PageTemplate
{
    /** The site's folders (the compiled setups go to storage/cache). */
    public function __construct(
        private Paths $paths,
    ) {}

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: array<string, mixed>} [template path, extra view data]
     */
    public function prepare(string $file, array $data): array
    {
        /** @var mixed $returned */
        [$template, $returned] = $this->run($file, $data);
        $vars = Value::named($returned);

        unset($vars['__file']);

        foreach (array_keys($data) as $key) {
            unset($vars[$key]);
        }

        return [$template, $vars];
    }

    /**
     * Runs the setup block: the template without it, and what the block returned (null
     * without one). Its variables, unless it returns a value of its own (a section's Section).
     *
     * @param array<string, mixed> $data
     * @return array{0: string, 1: mixed}
     */
    public function run(string $file, array $data): array
    {
        $source = (string) file_get_contents($file);
        $parsed = self::splitSetup($source);

        if (null === $parsed) {
            return [$file, null];
        }

        [$code, $useLines, $blockEnd] = $parsed;
        $hash = hash('xxh128', "{$file}\0{$source}");
        $dir = $this->paths->cache('pages-src');
        $setup = "{$dir}/{$hash}.setup.php";
        $template = "{$dir}/{$hash}.php";

        $isFile = is_file($template);

        if (! $isFile) {
            $setupLines = substr_count(substr($source, offset: 0, length: $blockEnd), needle: "\n");
            $rest = substr($source, $blockEnd);

            // Write setup first so concurrent readers that see $template already have $setup on disk.
            Files::writeAtomic($setup, "<?php {$code}\nreturn get_defined_vars();\n");
            Files::writeAtomic($template, ('' === $useLines ? '' : "<?php {$useLines} ?>") . str_repeat("\n", $setupLines) . $rest);
        }

        return [$template, SiteFile::run($setup, $data)];
    }

    /**
     * Extracts a leading `<?php ... ?>` setup block, top-level `use` lines and byte offset of the closing tag.
     *
     * @return array{0: string, 1: string, 2: int}|null
     */
    private static function splitSetup(string $source): ?array
    {
        $tokens = PhpToken::tokenize($source);
        $first = $tokens[0] ?? null;

        if (null !== $first && T_INLINE_HTML === $first->id && '' === trim($first->text)) {
            $tokens = array_values(array_slice($tokens, offset: 1));
            $first = $tokens[0] ?? null;
        }

        if (null === $first || T_OPEN_TAG !== $first->id) {
            return null;
        }

        $close = null;
        $bodyTokens = [];
        $hasCode = false;

        foreach (array_slice($tokens, offset: 1) as $token) {
            if (T_CLOSE_TAG === $token->id) {
                $close = $token;
                break;
            }

            $ignorable = $token->isIgnorable();

            if (! $ignorable) {
                $hasCode = true;
            }

            $bodyTokens[] = $token;
        }

        if (null === $close || ! $hasCode) {
            return null;
        }

        $openEnd = $first->pos + strlen($first->text);
        $code = substr($source, $openEnd, $close->pos - $openEnd);
        $blockEnd = $close->pos + strlen($close->text);

        return [$code, self::topLevelUses($bodyTokens), $blockEnd];
    }

    /**
     * Collects top-level `use ...;` statements (including group uses), ignoring closure/trait uses.
     *
     * @param list<PhpToken> $tokens
     */
    private static function topLevelUses(array $tokens): string
    {
        $uses = [];
        $depth = 0;
        $inUse = false;
        $buffer = '';

        foreach ($tokens as $index => $token) {
            if ($inUse) {
                $buffer .= $token->text;

                if (';' === $token->text) {
                    $uses[] = trim($buffer);
                    $buffer = '';
                    $inUse = false;
                }

                continue;
            }

            if (0 === $depth && T_USE === $token->id) {
                $next = self::nextSignificantText($tokens, $index + 1);

                if ('(' !== $next) {
                    $inUse = true;
                    $buffer = $token->text;

                    continue;
                }
            }

            if ('{' === $token->text) {
                $depth++;
            }

            if ('}' === $token->text) {
                $depth--;
            }
        }

        return implode(' ', $uses);
    }

    /** @param list<PhpToken> $tokens */
    private static function nextSignificantText(array $tokens, int $start): string
    {
        foreach (array_slice($tokens, $start) as $token) {
            $ignorable = $token->isIgnorable();

            if (! $ignorable) {
                return $token->text;
            }
        }

        return '';
    }
}
