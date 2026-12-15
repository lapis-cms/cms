<?php

declare(strict_types=1);

use Lapis\Content\BlockDiff;

it('diffs plain text blocks across added, modified, removed and unchanged states', function () {
    expect(BlockDiff::compare('text', null, 'Hello'))
        ->toMatchArray(['kind' => 'text', 'status' => 'added', 'segments' => [['op' => 'added', 'text' => 'Hello']]]);

    expect(BlockDiff::compare('text', 'Hello world', 'Hello Lapis'))
        ->toMatchArray([
            'kind' => 'text',
            'status' => 'modified',
            'segments' => [
                ['op' => 'equal', 'text' => 'Hello '],
                ['op' => 'removed', 'text' => 'world'],
                ['op' => 'added', 'text' => 'Lapis'],
            ],
        ]);

    expect(BlockDiff::compare('text', 'Gone', ''))
        ->toMatchArray(['kind' => 'text', 'status' => 'removed', 'segments' => [['op' => 'removed', 'text' => 'Gone']]]);

    expect(BlockDiff::compare('text', 'Same', 'Same'))
        ->toMatchArray(['kind' => 'text', 'status' => 'unchanged']);
});

it('diffs richtext blocks as plain text and flags formatting-only changes', function () {
    $diff = BlockDiff::compare('richtext', '<p>Welcome to <em>old</em> site</p>', '<p>Welcome to <strong>new</strong> site</p>');

    expect($diff['kind'])
        ->toBe('text')
        ->and($diff['status'])
        ->toBe('modified')
        ->and($diff['segments'])
        ->toBe([
            ['op' => 'equal', 'text' => 'Welcome to '],
            ['op' => 'removed', 'text' => 'old'],
            ['op' => 'added', 'text' => 'new'],
            ['op' => 'equal', 'text' => ' site'],
        ]);

    $formattingOnly = BlockDiff::compare('richtext', '<p>Same words</p>', '<p><strong>Same words</strong></p>');

    expect($formattingOnly['status'])
        ->toBe('modified')
        ->and($formattingOnly['formatting_only'] ?? false)
        ->toBeTrue()
        ->and($formattingOnly['segments'])
        ->toBe([['op' => 'equal', 'text' => 'Same words']]);
});

it('diffs image blocks across src, alt and focal point', function () {
    $diff = BlockDiff::compare(
        'image',
        ['src' => '/uploads/old.jpg', 'alt' => 'Old photo', 'focus' => [0.5, 0.5]],
        ['src' => '/uploads/new.jpg', 'alt' => 'New photo', 'focus' => [0.25, 0.75]],
    );

    expect($diff['kind'])
        ->toBe('image')
        ->and($diff['status'])
        ->toBe('modified')
        ->and($diff['old'])
        ->toBe(['src' => '/uploads/old.jpg', 'alt' => 'Old photo', 'focus' => '50% 50%'])
        ->and($diff['new'])
        ->toBe(['src' => '/uploads/new.jpg', 'alt' => 'New photo', 'focus' => '25% 75%'])
        ->and(array_column($diff['fields'], 'field'))
        ->toBe(['src', 'alt', 'focus'])
        ->and($diff['fields'][1]['segments'])
        ->toBe([
            ['op' => 'removed', 'text' => 'Old'],
            ['op' => 'added', 'text' => 'New'],
            ['op' => 'equal', 'text' => ' photo'],
        ]);
});

it('diffs link blocks across label, href and newTab', function () {
    $diff = BlockDiff::compare(
        'link',
        ['label' => 'Read more', 'href' => '/old', 'newTab' => false],
        ['label' => 'Learn more', 'href' => '/new', 'newTab' => true],
    );

    expect($diff['kind'])
        ->toBe('link')
        ->and($diff['status'])
        ->toBe('modified')
        ->and(array_column($diff['fields'], 'field'))
        ->toBe(['label', 'href', 'newTab'])
        ->and($diff['fields'][1])
        ->toBe(['field' => 'href', 'old' => '/old', 'new' => '/new'])
        ->and($diff['fields'][2])
        ->toBe(['field' => 'newTab', 'old' => 'false', 'new' => 'true']);
});

it('diffs repeat blocks with added, removed and reordered counts', function () {
    $diff = BlockDiff::compare('repeat', ['a1', 'b2', 'c3'], ['c3', 'a1', 'd4', 'e5']);

    expect($diff)->toBe([
        'kind' => 'repeat',
        'status' => 'modified',
        'old_count' => 3,
        'new_count' => 4,
        'added' => 2,
        'removed' => 1,
        'reordered' => true,
    ]);
});

it('diffs custom JSON object and list blocks cleanly', function () {
    $objectDiff = BlockDiff::compare(
        'hours',
        ['mon' => '9–17', 'tue' => '9–17'],
        ['mon' => '9–18', 'tue' => '9–17', 'sat' => '10–14'],
    );

    expect($objectDiff['kind'])
        ->toBe('json')
        ->and($objectDiff['status'])
        ->toBe('modified')
        ->and(array_column($objectDiff['fields'], 'field'))
        ->toBe(['mon', 'sat']);

    $listDiff = BlockDiff::compare(
        'items',
        [['title' => 'A'], ['title' => 'B']],
        [['title' => 'A'], ['title' => 'B2'], ['title' => 'C']],
    );

    expect($listDiff)->toBe([
        'kind' => 'json',
        'status' => 'modified',
        'old_count' => 2,
        'new_count' => 3,
        'added' => 1,
        'removed' => 0,
        'changed' => 1,
    ]);
});
