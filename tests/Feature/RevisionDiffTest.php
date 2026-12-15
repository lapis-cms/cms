<?php

declare(strict_types=1);

it('returns structured text and richtext diffs in the pending API', function () {
    $page = $this
        ->page('about', 'About')
        ->withBlocks([
            'title' => 'About our team',
            'body' => ['type' => 'richtext', 'value' => '<p>Old paragraph text</p>'],
        ])
        ->page;

    $this->actingAsEditor();

    $this->api()->saveBlock($page->scope(), 'title', 'About our studio', 'text')->assertOk();
    $this->api()->saveBlock($page->scope(), 'subtitle', 'Brand new tagline', 'text')->assertOk();
    $this->api()->saveBlock($page->scope(), 'body', '<p>New paragraph text</p><script>alert(1)</script>', 'richtext')->assertOk();

    $response = $this->api()->pending()->assertOk();
    /** @var array{items: list<array<string, mixed>>} $payload */
    $payload = $response->body;
    $byName = array_column($payload['items'], null, 'name');

    expect($byName['title']['diff'])->toBe([
        'kind' => 'text',
        'status' => 'modified',
        'segments' => [
            ['op' => 'equal', 'text' => 'About our '],
            ['op' => 'removed', 'text' => 'team'],
            ['op' => 'added', 'text' => 'studio'],
        ],
    ]);

    expect($byName['subtitle']['diff'])->toBe([
        'kind' => 'text',
        'status' => 'added',
        'segments' => [
            ['op' => 'added', 'text' => 'Brand new tagline'],
        ],
    ]);

    expect($byName['body']['diff']['kind'])
        ->toBe('text')
        ->and($byName['body']['diff']['status'])
        ->toBe('modified')
        ->and($byName['body']['diff']['segments'])
        ->toBe([
            ['op' => 'removed', 'text' => 'Old'],
            ['op' => 'added', 'text' => 'New'],
            ['op' => 'equal', 'text' => ' paragraph text'],
        ]);
});

it('returns structured image, link and repeat diffs in the pending API', function () {
    $page = $this
        ->page('about', 'About')
        ->withBlocks([
            'hero' => ['type' => 'image', 'value' => ['src' => '/uploads/a.jpg', 'alt' => 'Old alt']],
            'cta' => ['type' => 'link', 'value' => ['label' => 'Contact', 'href' => '/contact', 'newTab' => false]],
            'cards' => ['type' => 'repeat', 'value' => ['a1', 'b2']],
        ])
        ->page;

    $this->actingAsEditor();

    $this->api()->saveBlock($page->scope(), 'hero', ['src' => '/uploads/b.jpg', 'alt' => 'New alt'], 'image')->assertOk();
    $this->api()->saveBlock($page->scope(), 'cta', ['label' => 'Email us', 'href' => '/email', 'newTab' => true], 'link')->assertOk();
    $this->api()->saveBlock($page->scope(), 'cards', ['b2', 'a1', 'c3'], 'repeat')->assertOk();

    $response = $this->api()->pending()->assertOk();
    /** @var array{items: list<array<string, mixed>>} $payload */
    $payload = $response->body;
    $byName = array_column($payload['items'], null, 'name');

    expect($byName['hero']['diff']['kind'])
        ->toBe('image')
        ->and($byName['hero']['diff']['status'])
        ->toBe('modified')
        ->and(array_column($byName['hero']['diff']['fields'], 'field'))
        ->toBe(['src', 'alt']);

    expect($byName['cta']['diff']['kind'])
        ->toBe('link')
        ->and($byName['cta']['diff']['status'])
        ->toBe('modified')
        ->and(array_column($byName['cta']['diff']['fields'], 'field'))
        ->toBe(['label', 'href', 'newTab']);

    expect($byName['cards']['diff'])->toBe([
        'kind' => 'repeat',
        'status' => 'modified',
        'old_count' => 2,
        'new_count' => 3,
        'added' => 1,
        'removed' => 0,
        'reordered' => true,
    ]);
});

it('returns previous-revision and restore diffs in the revisions API', function () {
    $this->actingAsEditor();

    foreach (['First draft', 'Second draft', 'Third final draft'] as $value) {
        $this->api()->saveBlock('global', 'banner', $value, 'text')->assertOk();
        $this->api()->publish()->assertOk();
    }

    $response = $this->http->get('/_lapis/api/revisions?scope=global&name=banner&type=text')->assertOk();
    /** @var array{items: list<array<string, mixed>>} $payload */
    $payload = $response->body;
    $items = $payload['items'];

    expect($items)->toHaveCount(3);

    // Latest revision (currently published): diff vs previous ("Second draft" -> "Third final draft"), no restore_diff.
    expect($items[0]['value'])
        ->toBe('Third final draft')
        ->and($items[0]['restore_diff'])
        ->toBeNull()
        ->and($items[0]['diff'])
        ->toBe([
            'kind' => 'text',
            'status' => 'modified',
            'segments' => [
                ['op' => 'removed', 'text' => 'Second'],
                ['op' => 'added', 'text' => 'Third final'],
                ['op' => 'equal', 'text' => ' draft'],
            ],
        ]);

    // Middle revision: diff vs oldest, restore_diff vs current live ("Third final draft" -> "Second draft").
    expect($items[1]['value'])
        ->toBe('Second draft')
        ->and($items[1]['diff'])
        ->toBe([
            'kind' => 'text',
            'status' => 'modified',
            'segments' => [
                ['op' => 'removed', 'text' => 'First'],
                ['op' => 'added', 'text' => 'Second'],
                ['op' => 'equal', 'text' => ' draft'],
            ],
        ])
        ->and($items[1]['restore_diff'])
        ->toBe([
            'kind' => 'text',
            'status' => 'modified',
            'segments' => [
                ['op' => 'removed', 'text' => 'Third final'],
                ['op' => 'added', 'text' => 'Second'],
                ['op' => 'equal', 'text' => ' draft'],
            ],
        ]);

    // Oldest revision: initial version (added), restore_diff vs current live.
    expect($items[2]['value'])
        ->toBe('First draft')
        ->and($items[2]['diff'])
        ->toBe([
            'kind' => 'text',
            'status' => 'added',
            'segments' => [
                ['op' => 'added', 'text' => 'First draft'],
            ],
        ])
        ->and($items[2]['restore_diff'])
        ->toBe([
            'kind' => 'text',
            'status' => 'modified',
            'segments' => [
                ['op' => 'removed', 'text' => 'Third final'],
                ['op' => 'added', 'text' => 'First'],
                ['op' => 'equal', 'text' => ' draft'],
            ],
        ]);
});
