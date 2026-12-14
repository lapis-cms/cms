<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

use function preg_match;
use function stripos;
use function strlen;
use function strripos;
use function substr_replace;

use const PREG_OFFSET_CAPTURE;

/**
 * A full page was rendered (not htmx fragments). Handlers may change $html,
 * usually with addToHead() / addToHeadStart() (e.g. JSON-LD, Consent Mode, GTM)
 * or addToBody() / addToBodyStart() (a banner, a script, GTM noscript). Runs
 * before the page is cached and before the editor is injected.
 */
final class PageRendered
{
    /** The page, and its HTML, which the handlers may change. */
    public function __construct(
        public readonly Page $page,
        public string $html,
    ) {}

    /** Puts HTML right after the first opening <head> tag: nothing happens on a page without one. */
    public function addToHeadStart(string $html): void
    {
        $this->insertAfterOpeningTag('head', $html);
    }

    /** Puts HTML before the page's </head>, the first (a script in the body may hold one): nothing happens on a page without one. */
    public function addToHead(string $html): void
    {
        $position = stripos($this->html, needle: '</head>');

        if (false !== $position) {
            $this->html = substr_replace($this->html, $html, $position, length: 0);
        }
    }

    /** Puts HTML right after the first opening <body> tag: nothing happens on a page without one. */
    public function addToBodyStart(string $html): void
    {
        $this->insertAfterOpeningTag('body', $html);
    }

    /** Puts HTML before the page's </body>, the last, or at its end when it has none. */
    public function addToBody(string $html): void
    {
        $position = strripos($this->html, needle: '</body>');
        $this->html = false === $position ? $this->html . $html : substr_replace($this->html, $html, $position, length: 0);
    }

    /** Inserts HTML immediately after the first opening <$tag ...> tag. */
    private function insertAfterOpeningTag(string $tag, string $html): void
    {
        $matches = [];
        $matched = preg_match("/<{$tag}(?:\\s[^>]*)?>/i", $this->html, $matches, PREG_OFFSET_CAPTURE);

        if (1 !== $matched) {
            return;
        }

        $match = $matches[0] ?? null;

        if (null === $match) {
            return;
        }

        $offset = $match[1] + strlen($match[0]);
        $this->html = substr_replace($this->html, $html, $offset, length: 0);
    }
}
