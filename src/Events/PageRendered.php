<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Content\Page;

use function stripos;
use function strripos;
use function substr_replace;

/**
 * A full page was rendered (not htmx fragments). Handlers may change $html,
 * usually with addToHead() (e.g. JSON-LD) or addToBody() (a banner, a
 * script). Runs before the page is cached and before the editor is injected.
 */
final class PageRendered
{
    /** The page, and its HTML, which the handlers may change. */
    public function __construct(
        public readonly Page $page,
        public string $html,
    ) {}

    /** Puts HTML before the page's </head>, the first (a script in the body may hold one): nothing happens on a page without one. */
    public function addToHead(string $html): void
    {
        $position = stripos($this->html, needle: '</head>');

        if (false !== $position) {
            $this->html = substr_replace($this->html, $html, $position, length: 0);
        }
    }

    /** Puts HTML before the page's </body>, the last, or at its end when it has none. */
    public function addToBody(string $html): void
    {
        $position = strripos($this->html, needle: '</body>');
        $this->html = false === $position ? $this->html . $html : substr_replace($this->html, $html, $position, length: 0);
    }
}
