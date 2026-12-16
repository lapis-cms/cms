<?php

declare(strict_types=1);

namespace Lapis\Content;

use Lapis\Media\Placement;
use Lapis\Sections\Section;
use Lapis\Support\Html;
use Lapis\Support\HtmlSanitizer;
use Lapis\Support\SafeUrl;
use Lapis\Validation\ValueType;
use Override;

use function array_filter;
use function array_key_exists;
use function array_slice;
use function array_unique;
use function array_values;
use function is_array;
use function is_scalar;
use function is_string;
use function nl2br;
use function preg_match;
use function trim;

/**
 * The block types Lapis has itself.
 *
 * @internal Not part of the frozen API (docs/api-review.md): plugins use BlockType, templates <x-block>.
 */
// @mago-expect lint:cyclomatic-complexity the built-in block types: each method is one match over the same four cases.
enum BuiltInBlock: string implements BlockKind
{
    /** Plain text, one line or more. */
    case Text = 'text';
    /** Sanitized HTML. */
    case RichText = 'richtext';
    /** An image: src, alt, and the placement's rotation and crop. */
    case Image = 'image';
    /** A link: label and URL. */
    case Link = 'link';
    /** A repeat's item ids in order; saved through the block API, rendered by <x-repeat>. */
    case Repeat = 'repeat';
    /** The sections of an <x-sections> list in order, [{id, type}, …]; saved through the block API. */
    case Sections = 'sections';

    /** The block type's name. */
    #[Override]
    public function name(): string
    {
        return $this->value;
    }

    /** The value as stored: cleaned for its type. */
    #[Override]
    public function clean(mixed $value): mixed
    {
        return match ($this) {
            self::Text => ValueType::Multiline->clean($value) ?? '',
            self::RichText => is_string($value) ? HtmlSanitizer::clean($value) : '',
            self::Image => is_array($value) ? self::image($value) : null,
            self::Link => is_array($value)
                ? [
                    'href' => SafeUrl::normalize($value['href'] ?? '') ?? '',
                    'label' => is_scalar($value['label'] ?? null) ? trim((string) $value['label']) : '',
                    'newTab' => ValueType::yes($value['newTab'] ?? false),
                ] : null,
            self::Repeat => is_array($value)
                ? array_values(array_unique(array_slice(
                    array_filter($value, static fn (mixed $id): bool => is_string($id) && preg_match('/^[a-z0-9]{1,16}$/', $id) === 1),
                    offset: 0,
                    length: 500,
                )))
                : [],
            self::Sections => self::sections($value),
        };
    }

    /**
     * An image value: src, alt, and this placement's rotation and crop when it has them.
     *
     * @param array<array-key, mixed> $value
     * @return array{src: string, alt: string, rotate?: int, crop?: array{x: float, y: float, w: float, h: float}}
     */
    private static function image(array $value): array
    {
        $image = [
            'src' => SafeUrl::normalize($value['src'] ?? '') ?? '',
            'alt' => is_scalar($value['alt'] ?? null) ? trim((string) $value['alt']) : '',
        ];
        $rotate = Placement::rotation($value['rotate'] ?? 0);
        $crop = Placement::crop($value['crop'] ?? null);

        if (0 !== $rotate) {
            $image['rotate'] = $rotate;
        }

        if (null !== $crop) {
            $image['crop'] = $crop;
        }

        return $image;
    }

    /**
     * A sections value: items with an item id and a section type name, each id once, at most 500.
     *
     * @return list<array{id: string, type: string}>
     */
    private static function sections(mixed $value): array
    {
        $sections = [];

        /** @var mixed $item */
        foreach (is_array($value) ? $value : [] as $item) {
            /** @var mixed $id */
            $id = is_array($item) ? $item['id'] ?? null : null;
            /** @var mixed $type */
            $type = is_array($item) ? $item['type'] ?? null : null;
            $valid = is_string($id) && is_string($type) && 1 === preg_match('/^[a-z0-9]{1,16}$/', $id) && 1 === preg_match(Section::NAME, $type);

            if ($valid && ! array_key_exists($id, $sections)) {
                $sections[$id] = ['id' => $id, 'type' => $type];
            }
        }

        return array_slice(array_values($sections), offset: 0, length: 500);
    }

    /**
     * Whether a cleaned value has something to show (else the template's default).
     *
     * @mutation-free
     */
    #[Override]
    public function hasValue(mixed $value): bool
    {
        return match ($this) {
            self::Image => is_array($value) && ($value['src'] ?? '') !== '',
            self::Link => is_array($value) && (($value['label'] ?? '') !== '' || ($value['href'] ?? '') !== ''),
            self::Repeat, self::Sections => is_array($value) && [] !== $value,
            default => is_string($value) && '' !== $value,
        };
    }

    /** The block's HTML inside its tag. */
    #[Override]
    public function html(mixed $value, array $attributes): string
    {
        return match ($this) {
            self::RichText => (string) $value,
            self::Image, self::Repeat, self::Sections => '',
            self::Link => Html::e((string) ($value['label'] ?? '')),
            self::Text => null === ($attributes['multiline'] ?? null) ? Html::e((string) $value) : nl2br(Html::e((string) $value), use_xhtml: false),
        };
    }

    /** The tag that wraps the block. */
    #[Override]
    public function tag(): string
    {
        return match ($this) {
            self::Text => 'span',
            self::Image => 'img',
            self::Link => 'a',
            default => 'div',
        };
    }
}
