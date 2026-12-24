<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Content\BuiltInBlock;
use Lapis\Content\PluginBlock;
use Lapis\Support\SafeUrl;
use Lapis\Support\Value;

use function array_unique;
use function base64_encode;
use function implode;
use function in_array;
use function is_array;
use function is_scalar;
use function json_encode;
use function preg_split;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * The HTML attributes of a block's element: the template's own, what the
 * editor needs, and an image's or a link's.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity one concern, the attributes of a block's element, for each kind of block.
final class BlockAttributes
{
    /** Attributes of <x-block> that are Lapis's, not the element's. */
    private const array RESERVED = ['name', 'default', 'type', 'tag', 'global', 'src', 'alt', 'href', 'placeholder', 'multiline', 'label', 'size', 'fit', 'help'];

    /**
     * The template's scalar attributes, and the editor's data-lapis-* while editing.
     *
     * @return array<string, mixed>
     */
    public static function of(BlockView $view): array
    {
        $attributes = [];

        /** @var mixed $value */
        foreach ($view->attributes as $key => $value) {
            $own = in_array($key, self::RESERVED, strict: true) || ! is_scalar($value) && null !== $value;

            if (! $own) {
                $attributes[$key] = $value;
            }
        }

        return $view->editing ? self::editing($view, $attributes) : $attributes;
    }

    /**
     * An image's src, alt and its variant for the place (the template's own width, height and loading win).
     * An image without a src, outside the editor, gets src '' and is not shown.
     *
     * @param array<string, mixed> $attributes
     * @param ?array<array-key, mixed> $value the cleaned value
     *
     * @return array<string, mixed>
     */
    public static function image(BlockView $view, array $attributes, ?array $value): array
    {
        $src = null === $value ? $view->attribute('src') ?? '' : Value::text($value['src'] ?? '');
        $alt = null === $value ? $view->attribute('alt') ?? '' : Value::text($value['alt'] ?? '');

        if ('' === $src && $view->editing) {
            $src = self::placeholder();
        }

        if (null === $view->sources) {
            return ['src' => $src, 'alt' => $alt] + $attributes;
        }

        return (
            ['src' => $view->sources['src'], 'srcset' => $view->sources['srcset'], 'alt' => $alt]
            + $attributes
            + ['width' => $view->sources['width'], 'height' => $view->sources['height'], 'loading' => 'lazy', 'decoding' => 'async']
        );
    }

    /**
     * A link's safe href, and a new tab when the editor asked for one.
     *
     * @param array<string, mixed> $attributes
     * @param ?array<array-key, mixed> $value the cleaned value
     *
     * @return array<string, mixed>
     */
    public static function link(BlockView $view, array $attributes, ?array $value): array
    {
        $href = null === $value ? $view->attribute('href') ?? '#' : Value::text($value['href'] ?? '#');
        $attributes = ['href' => SafeUrl::normalize($href) ?? '#'] + $attributes;
        $newTab = null !== $value && true === ($value['newTab'] ?? false);

        if (! $newTab) {
            return $attributes;
        }

        $existingRel = trim(Value::text($attributes['rel'] ?? ''));
        $parts = '' === $existingRel ? [] : preg_split('/\s+/', $existingRel);
        $tokens = is_array($parts) ? $parts : [];
        $attributes['target'] = '_blank';
        $attributes['rel'] = implode(' ', array_unique([...$tokens, 'noopener', 'noreferrer']));

        return $attributes;
    }

    /**
     * What the editor reads from the element: the block's name, type, scope, draft, version and options.
     *
     * @param array<string, mixed> $attributes
     *
     * @return array<string, mixed>
     */
    private static function editing(BlockView $view, array $attributes): array
    {
        $image = BuiltInBlock::Image === $view->kind;
        $size = $view->attribute('size');

        $attributes['data-lapis-block'] = $view->name;
        $attributes['data-lapis-type'] = $view->type;
        $attributes['data-lapis-scope'] = $view->scope;
        $attributes['data-lapis-draft'] = $view->hasDraft;
        // Sent back on save: a block someone else saved since is a conflict, not overwritten.
        $attributes['data-lapis-version'] = (string) $view->version;
        $attributes['data-lapis-placeholder'] = $view->attribute('placeholder');
        // Field instructions for the editor: never in the public HTML.
        $attributes['data-lapis-help'] = $view->attribute('help');
        $attributes['data-lapis-multiline'] = $view->has('multiline');
        $attributes['data-lapis-fixed-size'] = $image && ($view->has('width') || $view->has('height'));
        // The editor asks the server for this place's variant after picking an image.
        $attributes['data-lapis-size'] = $image && null !== $size ? trim($size . ' ' . ($view->attribute('fit') ?? '')) : null;
        // Plugin block editors start from the displayed value, an image from its upload's src (not its variant's), crop and rotation.
        $sendValue = $view->kind instanceof PluginBlock || $image && $view->hasValue();
        $attributes['data-lapis-value'] = $sendValue ? json_encode($view->displayValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null;

        return $attributes;
    }

    /** A grey picture for an image block nobody filled yet, so editors can click it. */
    private static function placeholder(): string
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 240"><rect width="400" height="240" fill="#e7e5e4"/><path d="M150 160l40-50 30 36 20-24 40 38z" fill="#a8a29e"/><circle cx="250" cy="90" r="14" fill="#a8a29e"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
