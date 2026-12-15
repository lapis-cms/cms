<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\LapisConfig;
use Lapis\Paths;
use Lapis\Support\HtmlSanitizer;
use League\CommonMark\CommonMarkConverter;
use League\CommonMark\Exception\CommonMarkException;

use function file_get_contents;
use function is_file;
use function is_string;
use function trim;

/**
 * The agency's help for editors: the site's `help.md` (or LapisConfig::$editorHelp),
 * as Markdown turned into HTML and sanitized like editor content. Only editors get it.
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
final readonly class EditorHelp
{
    /** The site's folders and configuration. */
    public function __construct(
        private Paths $paths,
        private LapisConfig $config,
    ) {}

    /** The help as safe HTML, or null when the site has no help file (or an empty one). */
    public function html(): ?string
    {
        $file = $this->paths->root($this->config->editorHelp ?? 'help.md');
        $exists = is_file($file);
        $text = $exists ? file_get_contents($file) : false;

        $text = is_string($text) ? trim($text) : '';

        if ('' === $text) {
            return null;
        }

        // Raw HTML in the Markdown is dropped by the converter, the rest goes through the sanitizer too.
        $converter = new CommonMarkConverter(['html_input' => 'strip', 'allow_unsafe_links' => false]);

        try {
            return HtmlSanitizer::clean($converter->convert($text)->getContent());
        } catch (CommonMarkException) {
            return null;
        }
    }
}
