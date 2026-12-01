<?php

declare(strict_types=1);

use Lapis\Content\BlockTypes;
use Lapis\Content\BuiltInBlock;

use function Tempest\Container\get;

/*
 * Block types through their one interface: the same clean() runs on save, on
 * revisions and on display, so these cases cover all three.
 */

$blockTypes = static fn (): BlockTypes => get(BlockTypes::class);

it('cleans every built-in type', function (string $type, mixed $value, mixed $clean) use ($blockTypes) {
    expect($blockTypes()->get($type)->clean($value))->toBe($clean);
})->with([
    'text: trimmed, no \r' => ['text', "  a\r\nb  ", "a\nb"],
    'text: not HTML-cleaned (escaped on display)' => ['text', '<b>x</b>', '<b>x</b>'],
    'text: an array is no text' => ['text', ['src' => '/a.jpg'], ''],
    'richtext: scripts and handlers go' => ['richtext', '<p onclick="x()">Hi</p><script>alert(1)</script>', '<p>Hi</p>'],
    'richtext: an array is no html' => ['richtext', ['x'], ''],
    'image: a safe address stays' => ['image', ['src' => ' /uploads/a.jpg ', 'alt' => ' A '], ['src' => '/uploads/a.jpg', 'alt' => 'A']],
    'image: javascript: goes' => ['image', ['src' => 'javascript:alert(1)', 'alt' => 'A'], ['src' => '', 'alt' => 'A']],
    'image: a string is no image' => ['image', '/a.jpg', null],
    'link: javascript: goes' => ['link', ['href' => "java\tscript:alert(1)", 'label' => 'Go'], ['href' => '', 'label' => 'Go', 'newTab' => false]],
    'link: a safe address stays' => ['link', ['href' => '/contact', 'label' => ' Write ', 'newTab' => 1], ['href' => '/contact', 'label' => 'Write', 'newTab' => true]],
    'repeat: only item ids, unique' => ['repeat', ['a1', 'a1', '../x', 7, 'b2'], ['a1', 'b2']],
    'repeat: a string is no order' => ['repeat', 'a1', []],
]);

it('knows which values count as filled', function (string $type, mixed $value, bool $filled) use ($blockTypes) {
    expect($blockTypes()->get($type)->hasValue($value))->toBe($filled);
})->with([
    ['text', '', false],
    ['text', 'a', true],
    ['image', ['src' => '', 'alt' => 'A'], false],
    ['image', ['src' => '/a.jpg', 'alt' => ''], true],
    ['link', ['href' => '', 'label' => '', 'newTab' => false], false],
    ['link', ['href' => '', 'label' => 'Go', 'newTab' => false], true],
]);

it('renders the inner html of a cleaned value', function (string $type, mixed $value, array $attributes, string $html) use ($blockTypes) {
    expect($blockTypes()->get($type)->html($value, $attributes))->toBe($html);
})->with([
    ['text', '<b>a</b>', [], '&lt;b&gt;a&lt;/b&gt;'],
    ['text', "a\nb", ['multiline' => true], "a<br>\nb"],
    ['richtext', '<p>Hi</p>', [], '<p>Hi</p>'],
    ['link', ['href' => '/', 'label' => '<i>', 'newTab' => false], [], '&lt;i&gt;'],
    ['image', ['src' => '/a.jpg', 'alt' => ''], [], ''],
]);

it('wraps plugin block types in the same interface', function () use ($blockTypes) {
    $hours = $blockTypes()->get('hours');

    expect($hours)
        ->not
        ->toBeNull()
        ->and($hours->name())
        ->toBe('hours')
        ->and($hours->hasValue(null))
        ->toBeFalse()
        ->and($hours->html($hours->clean([['days' => 'Saturday', 'closed' => true]]), []))
        ->toContain('<th scope="row">Saturday</th>');
});

it('cleans plugin types by their fields, against hostile input too', function (mixed $value, Closure $check) use ($blockTypes) {
    $hours = $blockTypes()->get('hours');
    $clean = $hours->clean($value);

    $check($clean, $hours->hasValue($clean) ? $hours->html($clean, []) : '');
})->with([
    'not a time of day: the row goes' => [
        [['days' => 'Mon', 'open' => '25:99', 'close' => 'javascript:alert(1)'], ['days' => 'Tue', 'open' => '9:05', 'close' => '17:00']],
        function (mixed $clean) {
            expect($clean)->toBe([['days' => 'Tue', 'open' => '09:05', 'close' => '17:00']]);
        },
    ],
    'tags in a text field: stripped, the rest escaped' => [
        [['days' => '<script>alert(1)</script>Mon & Tue <3', 'open' => '9:00', 'close' => '17:00']],
        function (mixed $clean, string $html) {
            expect($clean[0]['days'])
                ->not->toContain('<script>')->and($html)
                ->not->toContain('<script>')->toContain('Mon &amp; Tue');
        },
    ],
    'empty rows: no value' => [
        [['days' => '', 'open' => '', 'close' => '']],
        function (mixed $clean) {
            expect($clean)->toBeNull();
        },
    ],
    'not a list: no value' => [
        '<img src=x onerror=alert(1)>',
        function (mixed $clean) {
            expect($clean)->toBeNull();
        },
    ],
]);

it('refuses unknown types, and templates fall back to text', function () use ($blockTypes) {
    expect($blockTypes()->get('no-such-type'))
        ->toBeNull()
        ->and($blockTypes()->forTemplate('no-such-type'))
        ->toBe(BuiltInBlock::Text)
        // A repeat's order is saved through the block API, but <x-block type="repeat"> is no repeat.
        ->and($blockTypes()->get('repeat'))
        ->toBe(BuiltInBlock::Repeat)
        ->and($blockTypes()->forTemplate('repeat'))
        ->toBe(BuiltInBlock::Text)
        ->and($blockTypes()->forTemplate('image'))
        ->toBe(BuiltInBlock::Image);
});
