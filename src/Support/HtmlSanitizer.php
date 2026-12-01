<?php

declare(strict_types=1);

namespace Lapis\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer as Sanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerAction;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

use function preg_match;
use function preg_replace;
use function preg_replace_callback;
use function str_replace;
use function trim;

/**
 * Rich text from the inline editor, through Symfony's HTML sanitizer: an
 * allow-list of elements and attributes, links and images only to relative,
 * http(s), mailto and tel addresses. Unknown elements give way to their
 * content; scripts, frames, forms and the like go with theirs.
 *
 * Lapis adds two steps on the sanitized (well-formed) result: the editor's
 * b, i, div, h1, h5 and h6 become strong, em, p, h2 and h4, and a link that
 * opens a new tab gets rel="noopener noreferrer".
 *
 * @internal Not part of the frozen API (docs/api-review.md).
 */
final class HtmlSanitizer
{
    /** tag => allowed attributes (the renamed ones are allowed so their content keeps its place) */
    private const array ALLOWED = [
        'p' => [],
        'br' => [],
        'strong' => [],
        'b' => [],
        'em' => [],
        'i' => [],
        'u' => [],
        's' => [],
        'h1' => ['id'],
        'h2' => ['id'],
        'h3' => ['id'],
        'h4' => ['id'],
        'h5' => ['id'],
        'h6' => ['id'],
        'div' => [],
        'ul' => [],
        'ol' => ['start'],
        'li' => [],
        'blockquote' => [],
        'code' => [],
        'pre' => [],
        'hr' => [],
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'width', 'height', 'loading'],
        'figure' => [],
        'figcaption' => [],
        'sub' => [],
        'sup' => [],
        'mark' => [],
    ];

    /** Elements whose content is dropped together with the element. */
    private const array DROP = ['script', 'style', 'iframe', 'object', 'embed', 'template', 'noscript', 'form', 'input', 'button', 'select', 'textarea', 'svg', 'math'];

    /** The editor's tags that become Lapis's (b → strong, h1 → h2). */
    private const array RENAME = ['b' => 'strong', 'i' => 'em', 'div' => 'p', 'h1' => 'h2', 'h5' => 'h4', 'h6' => 'h4'];

    /** The HTML with only the allowed elements and attributes, and safe links. */
    public static function clean(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        // Symfony leaves <style> and <title> (elements of <head>) to the default action in a body,
        // which keeps their text: they go first, content and all. (If one slipped through, its
        // text would still be escaped: this is about tidiness, not safety.)
        $html = self::sanitizer()->sanitize(preg_replace('#<(style|title)\b[^>]*>.*?</\1\s*>#is', replacement: '', subject: $html) ?? $html);

        // Symfony's output is well-formed and escapes < and > everywhere but in tags,
        // so a tag name can be changed by its pattern.
        foreach (self::RENAME as $from => $to) {
            $html = preg_replace("#<(/?){$from}(?=[\\s>])#i", "<\$1{$to}", $html) ?? $html;
        }

        $html = preg_replace_callback('#<a\b[^>]*>#i', self::newTab(...), $html) ?? $html;
        // Void elements as HTML writes them (<br>, <img …>), not Symfony's XHTML " />".
        $html = str_replace(' />', replace: '>', subject: $html);

        return trim(preg_replace('#<p>(\s|&nbsp;|\x{00A0}|<br>)*</p>#u', replacement: '', subject: $html) ?? $html);
    }

    /**
     * A link that opens a new tab gets rel="noopener noreferrer" (whatever rel it had).
     *
     * @param array<array-key, string> $m
     */
    private static function newTab(array $m): string
    {
        $tag = $m[0] ?? '';
        $blank = 1 === preg_match('/\btarget="_blank"/i', $tag);

        if (! $blank) {
            return $tag;
        }

        $tag = preg_replace('#\srel="[^"]*"#i', replacement: '', subject: $tag) ?? $tag;

        return preg_replace('#^<a\b#i', replacement: '<a rel="noopener noreferrer"', subject: $tag) ?? $tag;
    }

    /** Symfony's sanitizer with Lapis's allow-list (made once). */
    private static function sanitizer(): Sanitizer
    {
        static $sanitizer = null;

        if (null === $sanitizer) {
            $config = new HtmlSanitizerConfig()
                ->defaultAction(HtmlSanitizerAction::Block)
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
                ->allowRelativeLinks()
                ->allowMediaSchemes(['http', 'https'])
                ->allowRelativeMedias()
                // Symfony cuts input after 20 000 bytes by default: a long text would lose its end.
                ->withMaxInputLength(-1);

            foreach (self::ALLOWED as $tag => $attributes) {
                $config = $config->allowElement($tag, $attributes);
            }

            foreach (self::DROP as $tag) {
                $config = $config->dropElement($tag);
            }

            $sanitizer = new Sanitizer($config);
        }

        return $sanitizer;
    }
}
