<?php

declare(strict_types=1);

namespace Lapis\Content;

use Lapis\Support\TextDiff;
use Lapis\Support\Value;
use Lapis\Validation\ValueType;

use function array_diff;
use function array_filter;
use function array_intersect;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function array_unique;
use function array_values;
use function count;
use function is_array;
use function is_bool;
use function is_numeric;
use function is_scalar;
use function is_string;
use function json_encode;
use function round;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Produces a structured, type-aware diff between two block values (published vs draft,
 * or revision vs previous/current). All text output is plain text; callers escape on render.
 *
 * @phpstan-import-type DiffSegment from TextDiff
 *
 * @internal Structured diff builder for the editor's Changes and History panels.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods structured diff per block type (text, richtext, image, link, repeat, JSON).
final class BlockDiff
{
    /** Maximum JSON fields returned in a structured plugin-block diff. */
    private const int MAX_JSON_FIELDS = 20;

    /**
     * Compares an old block value against a new block value for a given block type.
     *
     * @return array<string, mixed>
     */
    public static function compare(string $type, mixed $old, mixed $new): array
    {
        return match ($type) {
            BuiltInBlock::Text->value => self::diffText($old, $new, richText: false),
            BuiltInBlock::RichText->value => self::diffText($old, $new, richText: true),
            BuiltInBlock::Image->value => self::diffImage($old, $new),
            BuiltInBlock::Link->value => self::diffLink($old, $new),
            BuiltInBlock::Repeat->value => self::diffRepeat($old, $new),
            default => self::diffOther($old, $new),
        };
    }

    /**
     * Diffs a plain-text or rich-text block.
     *
     * @return array{kind: 'text', status: 'added'|'modified'|'removed'|'unchanged', segments: list<DiffSegment>, formatting_only?: bool}
     */
    // @mago-expect lint:no-boolean-flag-parameter selects plain text vs HTML-to-text conversion for built-in text blocks.
    private static function diffText(mixed $old, mixed $new, bool $richText): array
    {
        $rawOld = is_string($old) ? $old : '';
        $rawNew = is_string($new) ? $new : '';
        $oldText = $richText ? TextDiff::htmlToText($rawOld) : $rawOld;
        $newText = $richText ? TextDiff::htmlToText($rawNew) : $rawNew;

        $oldEmpty = '' === trim($oldText);
        $newEmpty = '' === trim($newText);
        $status = self::statusFromEmptiness($oldEmpty, $newEmpty, $rawOld === $rawNew);
        $segments = TextDiff::diff($oldText, $newText);

        $result = [
            'kind' => 'text',
            'status' => $status,
            'segments' => $segments,
        ];

        if ($richText && 'modified' === $status && $oldText === $newText && $rawOld !== $rawNew) {
            $result['formatting_only'] = true;
        }

        return $result;
    }

    /**
     * Diffs an image block (src, alt, and optional focal point).
     *
     * @return array{
     *     kind: 'image',
     *     status: 'added'|'modified'|'removed'|'unchanged',
     *     old: array{src: string, alt: string, focus: ?string},
     *     new: array{src: string, alt: string, focus: ?string},
     *     fields: list<array{field: 'src'|'alt'|'focus', old: string, new: string, segments?: list<DiffSegment>}>,
     * }
     */
    private static function diffImage(mixed $old, mixed $new): array
    {
        $oldImg = self::normalizeImage($old);
        $newImg = self::normalizeImage($new);

        $oldEmpty = '' === $oldImg['src'];
        $newEmpty = '' === $newImg['src'];
        $status = self::statusFromEmptiness($oldEmpty, $newEmpty, $oldImg === $newImg);

        $fields = [];

        if ($oldImg['src'] !== $newImg['src']) {
            $fields[] = ['field' => 'src', 'old' => $oldImg['src'], 'new' => $newImg['src']];
        }

        if ($oldImg['alt'] !== $newImg['alt']) {
            $fields[] = [
                'field' => 'alt',
                'old' => $oldImg['alt'],
                'new' => $newImg['alt'],
                'segments' => TextDiff::diff($oldImg['alt'], $newImg['alt']),
            ];
        }

        if ($oldImg['focus'] !== $newImg['focus']) {
            $fields[] = ['field' => 'focus', 'old' => $oldImg['focus'] ?? '', 'new' => $newImg['focus'] ?? ''];
        }

        return [
            'kind' => 'image',
            'status' => $status,
            'old' => $oldImg,
            'new' => $newImg,
            'fields' => $fields,
        ];
    }

    /**
     * Diffs a link block (label, href, newTab).
     *
     * @return array{
     *     kind: 'link',
     *     status: 'added'|'modified'|'removed'|'unchanged',
     *     fields: list<array{field: 'label'|'href'|'newTab', old: string, new: string, segments?: list<DiffSegment>}>,
     * }
     */
    private static function diffLink(mixed $old, mixed $new): array
    {
        $oldLink = self::normalizeLink($old);
        $newLink = self::normalizeLink($new);

        $oldEmpty = '' === $oldLink['label'] && '' === $oldLink['href'];
        $newEmpty = '' === $newLink['label'] && '' === $newLink['href'];
        $status = self::statusFromEmptiness($oldEmpty, $newEmpty, $oldLink === $newLink);

        $fields = [];

        if ($oldLink['label'] !== $newLink['label']) {
            $fields[] = [
                'field' => 'label',
                'old' => $oldLink['label'],
                'new' => $newLink['label'],
                'segments' => TextDiff::diff($oldLink['label'], $newLink['label']),
            ];
        }

        if ($oldLink['href'] !== $newLink['href']) {
            $fields[] = ['field' => 'href', 'old' => $oldLink['href'], 'new' => $newLink['href']];
        }

        if ($oldLink['newTab'] !== $newLink['newTab']) {
            $fields[] = [
                'field' => 'newTab',
                'old' => $oldLink['newTab'] ? 'true' : 'false',
                'new' => $newLink['newTab'] ? 'true' : 'false',
            ];
        }

        return [
            'kind' => 'link',
            'status' => $status,
            'fields' => $fields,
        ];
    }

    /**
     * Diffs a repeat block's ordered list of item IDs.
     *
     * @return array{
     *     kind: 'repeat',
     *     status: 'added'|'modified'|'removed'|'unchanged',
     *     old_count: int,
     *     new_count: int,
     *     added: int,
     *     removed: int,
     *     reordered: bool,
     * }
     */
    private static function diffRepeat(mixed $old, mixed $new): array
    {
        $oldIds = self::stringList($old);
        $newIds = self::stringList($new);

        $oldEmpty = [] === $oldIds;
        $newEmpty = [] === $newIds;
        $status = self::statusFromEmptiness($oldEmpty, $newEmpty, $oldIds === $newIds);

        $added = count(array_diff($newIds, $oldIds));
        $removed = count(array_diff($oldIds, $newIds));
        $oldKept = array_values(array_intersect($oldIds, $newIds));
        $newKept = array_values(array_intersect($newIds, $oldIds));

        return [
            'kind' => 'repeat',
            'status' => $status,
            'old_count' => count($oldIds),
            'new_count' => count($newIds),
            'added' => $added,
            'removed' => $removed,
            'reordered' => $oldKept !== $newKept,
        ];
    }

    /**
     * Diffs custom/plugin or JSON block values.
     *
     * @return array<string, mixed>
     */
    private static function diffOther(mixed $old, mixed $new): array
    {
        if ((null === $old || is_string($old)) && (null === $new || is_string($new))) {
            return self::diffText($old, $new, richText: false);
        }

        $oldEmpty = null === $old || '' === $old || [] === $old;
        $newEmpty = null === $new || '' === $new || [] === $new;
        $status = self::statusFromEmptiness($oldEmpty, $newEmpty, $old === $new);

        $oldArr = is_array($old) ? $old : [];
        $newArr = is_array($new) ? $new : [];

        if (self::isItemList($oldArr, $newArr)) {
            return self::diffJsonList($oldArr, $newArr, $status);
        }

        return self::diffJsonObject($oldArr, $newArr, $status);
    }

    /**
     * Summarizes changes between two JSON lists (e.g. plugin item arrays).
     *
     * @param array<array-key, mixed> $old
     * @param array<array-key, mixed> $new
     * @param 'added'|'modified'|'removed'|'unchanged' $status
     *
     * @return array{kind: 'json', status: 'added'|'modified'|'removed'|'unchanged', old_count: int, new_count: int, added: int, removed: int, changed: int}
     */
    private static function diffJsonList(array $old, array $new, string $status): array
    {
        $oldCount = count($old);
        $newCount = count($new);
        $shared = $oldCount < $newCount ? $oldCount : $newCount;
        $changed = 0;

        for ($i = 0; $i < $shared; $i++) {
            if (($old[$i] ?? null) === ($new[$i] ?? null)) {
                continue;
            }

            $changed++;
        }

        return [
            'kind' => 'json',
            'status' => $status,
            'old_count' => $oldCount,
            'new_count' => $newCount,
            'added' => $newCount > $oldCount ? $newCount - $oldCount : 0,
            'removed' => $oldCount > $newCount ? $oldCount - $newCount : 0,
            'changed' => $changed,
        ];
    }

    /**
     * Summarizes field-level changes between two associative arrays (plugin block data).
     *
     * @param array<array-key, mixed> $old
     * @param array<array-key, mixed> $new
     * @param 'added'|'modified'|'removed'|'unchanged' $status
     *
     * @return array{
     *     kind: 'json',
     *     status: 'added'|'modified'|'removed'|'unchanged',
     *     fields: list<array{field: string, status: 'added'|'modified'|'removed', old: string, new: string, segments?: list<DiffSegment>}>,
     *     more_fields?: int,
     * }
     */
    private static function diffJsonObject(array $old, array $new, string $status): array
    {
        $keys = array_values(array_unique([...array_keys($old), ...array_keys($new)]));
        $fields = [];
        $extra = 0;

        foreach ($keys as $key) {
            $hasOld = array_key_exists($key, $old);
            $hasNew = array_key_exists($key, $new);
            /** @var mixed $oldVal */
            $oldVal = $old[$key] ?? null;
            /** @var mixed $newVal */
            $newVal = $new[$key] ?? null;

            if ($hasOld && $hasNew && $oldVal === $newVal) {
                continue;
            }

            if (count($fields) >= self::MAX_JSON_FIELDS) {
                $extra++;

                continue;
            }

            $oldStr = self::stringify($oldVal);
            $newStr = self::stringify($newVal);
            $fieldStatus = match (true) {
                ! $hasOld || '' === $oldStr => 'added',
                ! $hasNew || '' === $newStr => 'removed',
                default => 'modified',
            };

            $entry = [
                'field' => (string) $key,
                'status' => $fieldStatus,
                'old' => $oldStr,
                'new' => $newStr,
            ];

            if (is_string($oldVal) && is_string($newVal)) {
                $entry['segments'] = TextDiff::diff($oldVal, $newVal);
            }

            $fields[] = $entry;
        }

        $result = [
            'kind' => 'json',
            'status' => $status,
            'fields' => $fields,
        ];

        if ($extra > 0) {
            $result['more_fields'] = $extra;
        }

        return $result;
    }

    /**
     * Computes the high-level change status from emptiness and equality flags.
     *
     * @return 'added'|'modified'|'removed'|'unchanged'
     */
    // @mago-expect lint:no-boolean-flag-parameter three predicates describing old/new emptiness and equality.
    private static function statusFromEmptiness(bool $oldEmpty, bool $newEmpty, bool $same): string
    {
        if ($same) {
            return 'unchanged';
        }

        if ($oldEmpty && ! $newEmpty) {
            return 'added';
        }

        if (! $oldEmpty && $newEmpty) {
            return 'removed';
        }

        return 'modified';
    }

    /**
     * Normalizes an image block value into src, alt and optional formatted focal point.
     *
     * @return array{src: string, alt: string, focus: ?string}
     */
    private static function normalizeImage(mixed $value): array
    {
        if (! is_array($value)) {
            return ['src' => '', 'alt' => '', 'focus' => null];
        }

        return [
            'src' => Value::text($value['src'] ?? ''),
            'alt' => Value::text($value['alt'] ?? ''),
            'focus' => self::formatFocus($value['focus'] ?? $value['focal'] ?? null),
        ];
    }

    /**
     * Formats an image focal point (e.g. [0.25, 0.75] or "25% 75%") into a readable string.
     */
    private static function formatFocus(mixed $focus): ?string
    {
        if (is_string($focus) && '' !== trim($focus)) {
            return trim($focus);
        }

        if (is_array($focus) && count($focus) === 2 && is_numeric($focus[0] ?? null) && is_numeric($focus[1] ?? null)) {
            $x = (int) round((float) $focus[0] * 100);
            $y = (int) round((float) $focus[1] * 100);

            return "{$x}% {$y}%";
        }

        return null;
    }

    /**
     * Normalizes a link block value into label, href and newTab.
     *
     * @return array{label: string, href: string, newTab: bool}
     */
    private static function normalizeLink(mixed $value): array
    {
        if (! is_array($value)) {
            return ['label' => '', 'href' => '', 'newTab' => false];
        }

        return [
            'label' => Value::text($value['label'] ?? ''),
            'href' => Value::text($value['href'] ?? ''),
            'newTab' => ValueType::yes($value['newTab'] ?? false),
        ];
    }

    /**
     * Extracts string IDs from a repeat value.
     *
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, is_string(...)));
    }

    /**
     * Whether both arrays should be diffed as an ordered list rather than keyed fields.
     *
     * @param array<array-key, mixed> $old
     * @param array<array-key, mixed> $new
     *
     * @pure
     */
    private static function isItemList(array $old, array $new): bool
    {
        if ([] === $old && [] === $new) {
            return false;
        }

        return ([] === $old || array_is_list($old)) && ([] === $new || array_is_list($new));
    }

    /** Converts a scalar or nested value into a compact readable string for diff display. */
    private static function stringify(mixed $value): string
    {
        if (null === $value) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($encoded) ? $encoded : '';
    }
}
