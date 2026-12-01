<?php

declare(strict_types=1);

use Lapis\Content\MediaLibrary;
use Lapis\View\Cms;
use Tempest\Http\Status;

/*
 * Every place a page can show an uploaded file: blocks, settings, page
 * properties (the sharing image), data tables and document collections.
 * Where it is used (the media library refuses to delete it) and where a
 * replacement with another format is written back.
 */

it('finds a file used only in a data table, and refuses to delete it', function () {
    $file = $this->upload('product.jpg', self::image(40, 30));
    $this->container->get(Cms::class)->data('products')->create(['name' => 'Croissant', 'image' => $file['url']]);
    $this->actingAsEditor();

    $usages = $this->http->get('/_lapis/api/media/item', ['id' => $file['id']])->assertOk()->body['usages'];

    expect(array_column($usages, 'kind'))
        ->toContain('data')
        ->and(implode(' ', array_column($usages, 'label')))
        ->toContain('Croissant');
    $this->api()->post('media/delete', ['id' => $file['id']])->assertStatus(Status::CONFLICT);
});

it('finds a file used in a setting, named by the setting', function () {
    $file = $this->upload('menu.jpg', self::image(40, 30));
    $this->settings(['menu' => [['label' => 'Gallery', 'url' => $file['url']]]]);

    $usages = $this->container->get(MediaLibrary::class)->usages($file['id']);

    expect($usages)->toContain(['kind' => 'setting', 'label' => 'Setting: menu', 'url' => null]);
});

it('finds a file used as a page\'s sharing image', function () {
    $file = $this->upload('share.jpg', self::image(40, 30));
    $this->page('about-us', 'About us')->with(['meta' => ['image' => $file['url']]]);

    $usages = $this->container->get(MediaLibrary::class)->usages($file['id']);

    expect(array_column($usages, 'url'))->toContain('/about-us');
});

it('finds a file linked from a document collection', function () {
    $file = $this->upload('answer.jpg', self::image(40, 30));
    $this->container->get(Cms::class)->data('faq')->create(['question' => 'Where is the menu?', 'answer' => "See {$file['url']}"]);

    $usages = $this->container->get(MediaLibrary::class)->usages($file['id']);

    expect(implode(' ', array_column($usages, 'label')))->toContain('Where is the menu?');
});

it('writes a replacement in another format back everywhere', function () {
    $file = $this->upload('everywhere.jpg', self::image(40, 30));
    $cms = $this->container->get(Cms::class);
    $product = $cms->data('products')->create(['name' => 'Bagel', 'image' => $file['url']]);
    $faq = $cms->data('faq')->create(['question' => 'A photo?', 'answer' => "Here: {$file['url']}"]);
    $this->page('about-us', 'About us')->with(['meta' => ['image' => $file['url']]]);

    $new = $this->container->get(MediaLibrary::class)->replace($file['id'], self::makeUpload('new.png', self::image(40, 30, 'png')));

    expect($new['url'])
        ->toEndWith('.png')
        ->and($cms->data('products')->find($product['id'])['image'])
        ->toBe($new['url'])
        ->and($cms->data('faq')->find($faq['id'])['answer'])
        ->toBe("Here: {$new['url']}")
        ->and($this->container->get(Lapis\Content\PageRepository::class)->findByPath('about-us')->meta['image'])
        ->toBe($new['url']);
});
