<?php

declare(strict_types=1);

use Lapis\Support\TextDiff;

it('returns empty for two empty strings and one equal segment for identical text', function () {
    expect(TextDiff::diff('', ''))
        ->toBeEmpty()
        ->and(TextDiff::diff('Hello world', 'Hello world'))
        ->toBe([
            ['op' => 'equal', 'text' => 'Hello world'],
        ]);
});

it('handles pure additions and pure removals', function () {
    expect(TextDiff::diff('', 'New headline'))
        ->toBe([
            ['op' => 'added', 'text' => 'New headline'],
        ])
        ->and(TextDiff::diff('Old headline', ''))
        ->toBe([
            ['op' => 'removed', 'text' => 'Old headline'],
        ]);
});

it('diffs word insertions, deletions and replacements', function () {
    $segments = TextDiff::diff('The quick brown fox jumps', 'The very quick red fox');

    expect($segments)->toBe([
        ['op' => 'equal', 'text' => 'The '],
        ['op' => 'added', 'text' => 'very '],
        ['op' => 'equal', 'text' => 'quick '],
        ['op' => 'removed', 'text' => 'brown'],
        ['op' => 'added', 'text' => 'red'],
        ['op' => 'equal', 'text' => ' fox'],
        ['op' => 'removed', 'text' => ' jumps'],
    ]);
});

it('handles UTF-8 text cleanly', function () {
    $segments = TextDiff::diff('Árvíztűrő tükörfúrógép', 'Árvíztűrő új tükörfúrógép');

    expect($segments)->toBe([
        ['op' => 'equal', 'text' => 'Árvíztűrő '],
        ['op' => 'added', 'text' => 'új '],
        ['op' => 'equal', 'text' => 'tükörfúrógép'],
    ]);
});

it('converts HTML to readable plain text and drops script and style contents', function () {
    $html = '<p>Hello <strong>world</strong>!</p><script>alert(1)</script><style>.x{color:red}</style><p>Second<br>line &amp; more</p>';

    expect(TextDiff::htmlToText($html))->toBe("Hello world!\nSecond\nline & more");
});

it('escapes HTML safely when rendering diff segments', function () {
    $segments = TextDiff::diff('Hi <b>there</b>', 'Hi <script>alert("xss")</script>');
    $html = TextDiff::toHtml($segments);

    expect($html)
        ->not
        ->toContain('<script>')
        ->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;')
        ->toContain('<del>&lt;b&gt;there&lt;/b&gt;</del>')
        ->toContain('<ins>&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;</ins>');
});

it('falls back cleanly on large texts without exhausting memory', function () {
    // > 450 distinct changed words per side -> exceeds word LCS budget -> falls back to line diff.
    $oldWords = [];
    $newWords = [];

    for ($i = 0; $i < 450; $i++) {
        $oldWords[] = "oldword{$i}";
        $newWords[] = "newword{$i}";
    }

    $old = "Header line\n" . implode(' ', $oldWords) . "\nFooter line";
    $new = "Header line\n" . implode(' ', $newWords) . "\nFooter line";

    $segments = TextDiff::diff($old, $new);

    $reconstructedOld = implode('', array_map(
        static fn (array $s): string => 'added' === $s['op'] ? '' : $s['text'],
        $segments,
    ));
    $reconstructedNew = implode('', array_map(
        static fn (array $s): string => 'removed' === $s['op'] ? '' : $s['text'],
        $segments,
    ));

    expect($reconstructedOld)
        ->toBe($old)
        ->and($reconstructedNew)
        ->toBe($new)
        ->and($segments[0])
        ->toBe(['op' => 'equal', 'text' => "Header line\n"]);
});

it('falls back to coarse removed and added when both words and lines exceed budget', function () {
    $oldLines = [];
    $newLines = [];

    for ($i = 0; $i < 450; $i++) {
        $oldLines[] = "oldline-{$i}";
        $newLines[] = "newline-{$i}";
    }

    $old = implode("\n", $oldLines);
    $new = implode("\n", $newLines);

    $segments = TextDiff::diff($old, $new);

    expect($segments)->toBe([
        ['op' => 'removed', 'text' => $old],
        ['op' => 'added', 'text' => $new],
    ]);
});
