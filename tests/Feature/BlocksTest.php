<?php

declare(strict_types=1);

use Lapis\Content\BlockRepository;
use Tempest\Http\Status;

it('shows the default content until a block is edited', function () {
    $this->assertSeeText($this->visit('/')->assertOk(), 'Home title');
});

it('shows published values to guests', function () {
    $this->page('', 'Home')->withBlocks(['title' => 'New title']);

    $response = $this->visit('/');

    $this->assertSeeText($response, 'New title')->assertDontSeeText($response, 'Home title');
});

it('keeps drafts away from guests', function () {
    $this->page('', 'Home')->withBlocks(['title' => 'Live'])->withDrafts(['title' => 'Draft']);

    $guest = $this->visit('/');
    $this->assertSeeText($guest, 'Live')->assertDontSeeText($guest, 'Draft');

    $this->actingAsEditor();
    $this->assertSeeText($this->visit('/'), 'Draft');
});

it('saves a draft, then publishes it through the API', function () {
    $this->actingAsEditor();

    $this->api()->saveBlock('path:contact', 'title', 'Write to us')->assertOk();
    $this->assertDraft('contact', 'title', 'Write to us');

    $this->api()->publish()->assertOk();
    $this->assertPublished('contact', 'title', 'Write to us');
});

it('discards drafts', function () {
    $page = $this->page('blog/first', 'First')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Old</p>']])->page;
    $this->actingAsEditor();

    $this->api()->saveBlock($page->scope(), 'body', '<p>New</p>', 'richtext')->assertOk();
    $this->api()->discard()->assertOk();

    $this->assertPublished('blog/first', 'body', '<p>Old</p>');
});

it('keeps a revision of every published value', function () {
    $this->actingAsEditor();

    foreach (['One', 'Two'] as $value) {
        $this->api()->saveBlock('global', 'footer_note', $value);
        $this->api()->publish();
    }

    $revisions = $this->container->get(BlockRepository::class)->revisions('global', 'footer_note');

    expect(array_column($revisions, 'value'))->toContain('Two');
    expect(count($revisions))->toBeGreaterThanOrEqual(2);
});

it('shares global blocks across pages', function () {
    $this->globals(['footer_note' => 'Shared footer']);

    $this->assertSeeText($this->visit('/'), 'Shared footer');
    $this->assertSeeText($this->visit('/contact'), 'Shared footer');
});

it('sanitizes rich text on save', function () {
    $this->actingAsEditor();

    $this->api()->saveBlock('path:', 'body', '<p>ok</p><script>alert(1)</script><img src=x onerror=alert(1)>', 'richtext')->assertOk();

    // The image stays (relative src is fine), the handler and the script go.
    $this->assertDraft('', 'body', '<p>ok</p><img src="x">');
});

it('rejects invalid blocks and scopes', function (array $block) {
    $this->actingAsEditor();

    $this->api()->post('block', $block)->assertStatus(Status::UNPROCESSABLE_CONTENT);
})->with([
    'no name' => [['scope' => 'global', 'name' => '', 'type' => 'text', 'value' => 'x']],
    'bad type' => [['scope' => 'global', 'name' => 'a', 'type' => 'php', 'value' => 'x']],
    'bad scope' => [['scope' => 'users', 'name' => 'a', 'type' => 'text', 'value' => 'x']],
    'path traversal' => [['scope' => 'path:../x', 'name' => 'a', 'type' => 'text', 'value' => 'x']],
]);

it('drops unsafe urls from link and image blocks', function () {
    $this->actingAsEditor();

    $this->api()->saveBlock('global', 'cta', ['href' => 'javascript:alert(1)', 'label' => 'Click'], 'link');
    $this->api()->saveBlock('global', 'hero', ['src' => 'javascript:alert(1)', 'alt' => 'Image'], 'image');

    $this->assertDraft('global', 'cta', ['href' => '', 'label' => 'Click', 'newTab' => false]);
    $this->assertDraft('global', 'hero', ['src' => '', 'alt' => 'Image']);
});

it('publishes and discards one page at a time', function () {
    $this->actingAsEditor();
    $one = $this->page('one', 'One')->page;
    $two = $this->page('two', 'Two')->page;

    $this->api()->saveBlock($one->scope(), 'title', 'One new');
    $this->api()->saveBlock($two->scope(), 'title', 'Two new');
    $this->api()->saveBlock('global', 'footer_note', 'Shared new');

    $this->api()->publish([$one->scope()])->assertOk()->assertJsonContains(['published' => 1, 'pending' => 2]);
    $this->assertPublished('one', 'title', 'One new');
    $this->assertDraft('two', 'title', 'Two new');

    $this->api()->discard(['global'])->assertOk()->assertJsonContains(['pending' => 1]);
    $this->assertDraft('two', 'title', 'Two new');

    $this->api()->publish(['path:x'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
    $this->api()->publish(['users'])->assertStatus(Status::UNPROCESSABLE_CONTENT);
});

it('treats :global="false" on x-block as a page block, not global', function () {
    $this->globals(['shared_key' => 'Global value']);
    $this->page('contact', 'Contact')->withBlocks(['shared_key' => 'Page value']);

    $file = $this->paths->cache('global-false-test.view.php');
    file_put_contents($file, data: '<div><x-block name="shared_key" :global="false">Default</x-block></div>');

    try {
        $renderer = $this->container->get(Lapis\View\PageRenderer::class);
        $page = $this->container->get(Lapis\Content\PageRepository::class)->findByPath('contact');
        $html = $renderer->render(new Lapis\Routing\ResolvedPage($page, $file));
        expect($html)->toContain('Page value')->not->toContain('Global value');
    } finally {
        $exists = is_file($file);
        if ($exists) {
            unlink($file);
        }
    }
});
