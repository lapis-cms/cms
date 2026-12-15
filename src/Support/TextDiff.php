<?php

declare(strict_types=1);

namespace Lapis\Support;

use function array_fill;
use function array_reverse;
use function array_slice;
use function count;
use function explode;
use function html_entity_decode;
use function implode;
use function is_array;
use function max;
use function min;
use function preg_replace;
use function preg_split;
use function str_replace;
use function strip_tags;
use function trim;

use const ENT_HTML5;
use const ENT_QUOTES;
use const PREG_SPLIT_DELIM_CAPTURE;
use const PREG_SPLIT_NO_EMPTY;

/**
 * Pure-PHP word/token diff engine using LCS with size guards.
 *
 * @phpstan-type DiffSegment array{op: 'equal'|'added'|'removed', text: string}
 *
 * @internal Diff helper for the editor's Changes and History panels.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods LCS word/line diff engine with prefix/suffix trimming and size-guarded fallback.
final class TextDiff
{
    /** Maximum DP cells (old tokens * new tokens) before falling back to line diff. */
    private const int MAX_MATRIX_CELLS = 160_000;

    /**
     * Computes a word-level diff between two plain-text strings.
     *
     * @return list<DiffSegment>
     */
    public static function diff(string $old, string $new): array
    {
        if ($old === $new) {
            return '' === $old ? [] : [['op' => 'equal', 'text' => $old]];
        }

        if ('' === $old) {
            return [['op' => 'added', 'text' => $new]];
        }

        if ('' === $new) {
            return [['op' => 'removed', 'text' => $old]];
        }

        $oldTokens = self::tokenizeWords($old);
        $newTokens = self::tokenizeWords($new);

        return self::diffTokens($oldTokens, $newTokens, allowLineFallback: true);
    }

    /**
     * Converts HTML (such as rich text) into readable plain text for diffing.
     * Strips script/style contents completely and preserves block line breaks.
     */
    public static function htmlToText(string $html): string
    {
        if ('' === trim($html)) {
            return '';
        }

        // Remove script/style/template element contents before stripping tags.
        $cleaned = (string) preg_replace('#<(script|style|template)\b[^>]*>.*?</\1>#is', replacement: '', subject: $html);
        // Turn block boundaries and <br> into newlines so adjacent paragraphs do not glue together.
        $cleaned = (string) preg_replace('#<br\s*/?>#i', replacement: "\n", subject: $cleaned);
        $cleaned = (string) preg_replace('#</(p|div|li|h[1-6]|blockquote|tr|section|article|header|footer|pre)>#i', replacement: "\n", subject: $cleaned);

        $plain = strip_tags($cleaned);
        $plain = html_entity_decode($plain, ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');
        $plain = str_replace(["\r\n", "\r"], replace: "\n", subject: $plain);
        $plain = (string) preg_replace('/[ \t]+/', replacement: ' ', subject: $plain);
        $plain = (string) preg_replace('/ *\n */', replacement: "\n", subject: $plain);
        $plain = (string) preg_replace("/\n{3,}/", replacement: "\n\n", subject: $plain);

        return trim($plain);
    }

    /**
     * Renders diff segments as safe, escaped HTML with `<ins>` and `<del>` tags.
     *
     * @param list<DiffSegment> $segments
     */
    public static function toHtml(array $segments): string
    {
        $out = '';

        foreach ($segments as $segment) {
            $escaped = Html::e($segment['text']);
            $out .= match ($segment['op']) {
                'added' => "<ins>{$escaped}</ins>",
                'removed' => "<del>{$escaped}</del>",
                'equal' => $escaped,
            };
        }

        return $out;
    }

    /**
     * Splits text into alternating word and whitespace tokens.
     *
     * @return list<string>
     */
    private static function tokenizeWords(string $text): array
    {
        $parts = preg_split('/(\s+)/u', $text, limit: -1, flags: PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? $parts : [$text];
    }

    /**
     * Splits text into line tokens, preserving trailing newlines on each line.
     *
     * @return list<string>
     */
    private static function tokenizeLines(string $text): array
    {
        $lines = explode("\n", $text);
        $last = count($lines) - 1;
        $tokens = [];

        foreach ($lines as $index => $line) {
            $tokens[] = $index < $last ? "{$line}\n" : $line;
        }

        return $tokens;
    }

    /**
     * Runs prefix/suffix trimming + LCS on token lists, with size-guarded fallback.
     *
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     *
     * @return list<DiffSegment>
     */
    private static function diffTokens(array $oldTokens, array $newTokens, bool $allowLineFallback): array
    {
        $oldCount = count($oldTokens);
        $newCount = count($newTokens);
        $prefixLen = self::commonPrefixLength($oldTokens, $newTokens);
        $suffixLen = self::commonSuffixLength($oldTokens, $newTokens, $prefixLen);

        $oldMid = array_slice($oldTokens, $prefixLen, $oldCount - $prefixLen - $suffixLen);
        $newMid = array_slice($newTokens, $prefixLen, $newCount - $prefixLen - $suffixLen);

        $segments = [];

        if ($prefixLen > 0) {
            $segments[] = ['op' => 'equal', 'text' => implode('', array_slice($oldTokens, offset: 0, length: $prefixLen))];
        }

        foreach (self::diffMiddle($oldMid, $newMid, $allowLineFallback) as $segment) {
            $segments[] = $segment;
        }

        if ($suffixLen > 0) {
            $segments[] = ['op' => 'equal', 'text' => implode('', array_slice($oldTokens, $oldCount - $suffixLen))];
        }

        return self::coalesce($segments);
    }

    /**
     * Counts matching tokens from the start of both lists.
     *
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     */
    private static function commonPrefixLength(array $oldTokens, array $newTokens): int
    {
        $limit = min(count($oldTokens), count($newTokens));
        $len = 0;

        while ($len < $limit && ($oldTokens[$len] ?? '') === ($newTokens[$len] ?? '')) {
            $len++;
        }

        return $len;
    }

    /**
     * Counts matching tokens from the end of both lists without overlapping the prefix.
     *
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     */
    private static function commonSuffixLength(array $oldTokens, array $newTokens, int $prefixLen): int
    {
        $oldCount = count($oldTokens);
        $newCount = count($newTokens);
        $limit = min($oldCount - $prefixLen, $newCount - $prefixLen);
        $len = 0;

        while ($len < $limit && ($oldTokens[$oldCount - 1 - $len] ?? '') === ($newTokens[$newCount - 1 - $len] ?? '')) {
            $len++;
        }

        return $len;
    }

    /**
     * Diffs the non-matching middle slices using LCS or falls back when too large.
     *
     * @param list<string> $oldMid
     * @param list<string> $newMid
     *
     * @return list<DiffSegment>
     */
    // @mago-expect lint:no-boolean-flag-parameter internal recursion guard between word-level and line-level passes.
    private static function diffMiddle(array $oldMid, array $newMid, bool $allowLineFallback): array
    {
        $m = count($oldMid);
        $n = count($newMid);

        if (0 === $m && 0 === $n) {
            return [];
        }

        if (0 === $m) {
            return [['op' => 'added', 'text' => implode('', $newMid)]];
        }

        if (0 === $n) {
            return [['op' => 'removed', 'text' => implode('', $oldMid)]];
        }

        if (($m * $n) > self::MAX_MATRIX_CELLS) {
            $oldText = implode('', $oldMid);
            $newText = implode('', $newMid);

            if ($allowLineFallback) {
                return self::diffTokens(self::tokenizeLines($oldText), self::tokenizeLines($newText), allowLineFallback: false);
            }

            return [
                ['op' => 'removed', 'text' => $oldText],
                ['op' => 'added', 'text' => $newText],
            ];
        }

        return self::lcs($oldMid, $newMid);
    }

    /**
     * Standard O(m*n) LCS backtracking on two token lists.
     *
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     *
     * @return list<DiffSegment>
     */
    private static function lcs(array $oldTokens, array $newTokens): array
    {
        $dp = self::buildLcsTable($oldTokens, $newTokens);

        return self::backtrackLcs($dp, $oldTokens, $newTokens);
    }

    /**
     * Builds the LCS dynamic programming table.
     *
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     *
     * @return list<list<int>>
     */
    private static function buildLcsTable(array $oldTokens, array $newTokens): array
    {
        $m = count($oldTokens);
        $n = count($newTokens);

        /** @var list<list<int>> $dp */
        $dp = array_fill(start_index: 0, count: $m + 1, value: array_fill(start_index: 0, count: $n + 1, value: 0));

        for ($i = 1; $i <= $m; $i++) {
            for ($j = 1; $j <= $n; $j++) {
                $dp[$i][$j] =
                    ($oldTokens[$i - 1] ?? '') === ($newTokens[$j - 1] ?? '')
                        ? ($dp[$i - 1][$j - 1] ?? 0) + 1
                        : max($dp[$i - 1][$j] ?? 0, $dp[$i][$j - 1] ?? 0);
            }
        }

        return $dp;
    }

    /**
     * Walks back through an LCS table to emit equal/added/removed segments.
     *
     * @param list<list<int>> $dp
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     *
     * @return list<DiffSegment>
     */
    private static function backtrackLcs(array $dp, array $oldTokens, array $newTokens): array
    {
        /** @var list<DiffSegment> $reversed */
        $reversed = [];
        $i = count($oldTokens);
        $j = count($newTokens);

        while ($i > 0 || $j > 0) {
            $oldPart = $oldTokens[$i - 1] ?? '';
            $newPart = $newTokens[$j - 1] ?? '';

            if ($i > 0 && $j > 0 && $oldPart === $newPart) {
                $reversed[] = ['op' => 'equal', 'text' => $oldPart];
                $i--;
                $j--;

                continue;
            }

            if ($j > 0 && ($i <= 0 || ($dp[$i][$j - 1] ?? 0) >= ($dp[$i - 1][$j] ?? 0))) {
                $reversed[] = ['op' => 'added', 'text' => $newPart];
                $j--;

                continue;
            }

            $reversed[] = ['op' => 'removed', 'text' => $oldPart];
            $i--;
        }

        return array_reverse($reversed);
    }

    /**
     * Merges adjacent segments with the same operation.
     *
     * @param list<DiffSegment> $segments
     *
     * @return list<DiffSegment>
     */
    private static function coalesce(array $segments): array
    {
        /** @var list<DiffSegment> $merged */
        $merged = [];
        /** @var 'equal'|'added'|'removed'|null $currentOp */
        $currentOp = null;
        $currentText = '';

        foreach ($segments as $segment) {
            if ('' === $segment['text']) {
                continue;
            }

            if ($currentOp === $segment['op']) {
                $currentText .= $segment['text'];

                continue;
            }

            if (null !== $currentOp) {
                $merged[] = ['op' => $currentOp, 'text' => $currentText];
            }

            $currentOp = $segment['op'];
            $currentText = $segment['text'];
        }

        if (null !== $currentOp) {
            $merged[] = ['op' => $currentOp, 'text' => $currentText];
        }

        return $merged;
    }
}
