<?php

declare(strict_types=1);

use Lapis\Content\MediaLibrary;
use Lapis\Media\ImageProcessor;
use Lapis\Media\Variants;
use Lapis\Tests\NoSuchImageDriver;
use Tempest\Http\Status;

it('makes a variant in the size the place asks for, at 1x and 2x, as WebP', function () {
    $file = $this->upload('portrait.jpg', self::image(1600, 1000));
    $this->useImage('images', 'portrait', $file, 'Portrait');

    $img = $this->imageTag($this->visit('/images')->assertOk(), 'Portrait');

    expect($img['src'])
        ->toStartWith('/uploads/' . Variants::DIR . '/')
        ->toEndWith('.webp')
        ->and($img['width'])
        ->toBe('440')
        ->and($img['height'])
        ->toBe('528')
        ->and($img['loading'])
        ->toBe('lazy')
        ->and($this->variantSize($img['src']))
        ->toBe([440, 528]);

    [$one, $two] = explode(', ', $img['srcset']);
    expect($this->variantSize(explode(' ', $two)[0]))
        ->toBe([833, 1000]) // the biggest 440:528 crop of 1600×1000, no upscaling
        ->and($one)
        ->toEndWith(' 1x');
});

it('makes the variant from the cleaned address, like the image it shows', function () {
    // An address stored untrimmed (an old value, a restored backup): the block shows it trimmed, and its variant comes from the same value.
    $file = $this->upload('legacy.jpg', self::image(1600, 1000));
    $this->page('images')->withBlocks(['portrait' => ['type' => 'image', 'value' => ['src' => "  {$file['url']}  ", 'alt' => 'Portrait']]]);

    $img = $this->imageTag($this->visit('/images')->assertOk(), 'Portrait');

    expect($img['src'])
        ->toStartWith('/uploads/' . Variants::DIR . '/')
        ->and($img['width'])
        ->toBe('440')
        ->and($img)
        ->toHaveKey('srcset');
});

it('shows the original, and still takes uploads, without an image driver', function () {
    // As without ext-gd: Intervention's driver cannot load.
    $this->container->config(new Intervention\Image\Tempest\Config(driver: NoSuchImageDriver::class));
    foreach ([ImageProcessor::class, MediaLibrary::class, Variants::class, Lapis\Seo\OgImage::class] as $class) {
        $this->container->unregister($class);
    }

    $file = $this->upload('portrait.jpg', self::image(1600, 1000));
    $this->useImage('images', 'portrait', $file, 'Portrait');

    expect($this->imageTag($this->visit('/images')->assertOk(), 'Portrait')['src'])
        ->toBe($file['url'])
        ->and($this->container->get(Lapis\Seo\OgImage::class)->url('A page', 'Site'))
        ->toBeNull();
    $this->console->call('doctor')->assertContains('no image driver');
});

it('never upscales a small original', function () {
    $file = $this->upload('small.jpg', self::image(300, 200));
    $this->useImage('images', 'portrait', $file, 'Portrait');

    $img = $this->imageTag($this->visit('/images'), 'Portrait');

    // The largest 440:528 crop of a 300×200 image.
    expect($this->variantSize($img['src']))
        ->toBe([166, 199])
        ->and($img)
        ->not
        ->toHaveKey('srcset')
        ->and(Variants::filesOf($this->paths, $file['path']))
        ->toHaveCount(1); // no useless 2x file
});

it('keeps the ratio for width-only sizes', function () {
    $this->useImage('images', 'wide', $this->upload('wide.jpg', self::image(1600, 1000)), 'Wide');

    $img = $this->imageTag($this->visit('/images'), 'Wide');

    expect($this->variantSize($img['src']))->toBe([800, 500]);
});

it('uses named sizes from lapis.config.php', function () {
    $this->useImage('images', 'card', $this->upload('card.png', self::image(900, 900, 'png')), 'Card');

    expect($this->variantSize($this->imageTag($this->visit('/images'), 'Card')['src']))->toBe([300, 200]);
});

it('re-encodes images without a size too (no original on the page)', function () {
    $file = $this->upload('large.jpg', self::image(2400, 1200));
    $this->useImage('images', 'free', $file, 'Without dimensions');

    $img = $this->imageTag($this->visit('/images'), 'Without dimensions');

    expect($img['src'])
        ->not
        ->toBe($file['url'])
        ->and($this->variantSize($img['src']))
        ->toBe([2000, 1000]);
});

it('leaves SVGs and asset images alone', function () {
    $svg = $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><rect width="10" height="10"/></svg>');
    $this->useImage('images', 'portrait', $svg, 'Portrait');

    expect($this->imageTag($this->visit('/images'), 'Portrait')['src'])
        ->toBe($svg['url'])
        ->and($this->imageTag($this->visit('/'), 'Portrait')['src'])
        ->toStartWith('/assets/images/portrait');
});

it('crops around the focus point', function () {
    $file = $this->upload('focus.jpg', self::image(1600, 800));
    $this->useImage('images', 'card', $file, 'Card');
    $media = $this->container->get(MediaLibrary::class);

    $centre = $this->imageTag($this->visit('/images'), 'Card')['src'];

    // Focus on the right edge: the crop comes from the blue/yellow half.
    $media->update($file['id'], ['focus_x' => 1.0, 'focus_y' => 0.5]);
    $right = $this->imageTag($this->visit('/images'), 'Card')['src'];

    expect($right)->not->toBe($centre);

    $image = imagecreatefromwebp($this->paths->uploads(rawurldecode(substr($right, strlen('/uploads/')))));
    $rgb = imagecolorat($image, x: 290, y: 10);
    expect(($rgb >> 16) & 0xff)->toBeLessThan(0x80); // blue-ish, not the red left quarter
});

it('removes stale variants with media:prune', function () {
    $file = $this->upload('old.jpg', self::image(1200, 800));
    $this->useImage('images', 'card', $file, 'Card');
    $this->visit('/images');

    $this->container->get(MediaLibrary::class)->update($file['id'], ['focus_x' => 0.1]);
    $this->visit('/images');
    expect(Variants::filesOf($this->paths, $file['path']))->toHaveCount(4); // 1x and 2x for the old and for the new focus point

    $this->console->call('media:prune')->assertSuccess();

    $left = Variants::filesOf($this->paths, $file['path']);
    expect($left)->toHaveCount(2);

    foreach ($left as $variant) {
        expect($variant)->toContain('-f1050.'); // focus 0.1 / 0.5
    }
});

it('scales a huge original down on upload', function () {
    $file = $this->upload('ora.jpg', self::image(6400, 100));

    expect([$file['width'], $file['height']])->toBe([6000, 94]);
});

it('knows where a file is used and refuses to delete it then', function () {
    $file = $this->upload('used.jpg', self::image(400, 300));
    $this->useImage('images', 'portrait', $file, 'Portrait');
    $this->page('about-us', 'About us')->withDrafts(['hero' => ['type' => 'image', 'value' => ['src' => $file['url'], 'alt' => '']]]);
    $this->actingAsEditor();

    $data = $this->http->get('/_lapis/api/media/item', ['id' => $file['id']])->assertOk()->body;
    expect(array_column($data['usages'], 'url'))->toContain('/images', '/about-us')->and(array_column($data['usages'], 'draft'))->toContain(true);

    $this->api()->post('media/delete', ['id' => $file['id']])->assertStatus(Status::CONFLICT);
    expect($this->paths->uploads($file['path']))->toBeFile();

    $this->visit('/images'); // makes variants
    $this->api()->post('media/delete', ['id' => $file['id'], 'force' => true])->assertOk();

    expect($this->paths->uploads($file['path']))
        ->not
        ->toBeFile()
        ->and(Variants::filesOf($this->paths, $file['path']))
        ->toBeEmpty();
});

it('replaces a file everywhere it is used', function () {
    $file = $this->upload('replace.jpg', self::image(800, 600));
    $this->useImage('images', 'portrait', $file, 'Portrait');
    $media = $this->container->get(MediaLibrary::class);

    // Same format: same URL, new content.
    $same = $media->replace($file['id'], self::makeUpload('new.jpg', self::image(1000, 1000)));
    expect($same['url'])->toBe($file['url'])->and($same['width'])->toBe(1000);

    // Another format: the blocks point to the new URL.
    $png = $media->replace($file['id'], self::makeUpload('new.png', self::image(500, 500, 'png')));
    expect($png['url'])
        ->toEndWith('.png')
        ->and($this->paths->uploads($file['path']))
        ->not->toBeFile();
    $this->assertPublished('images', 'portrait', ['src' => $png['url'], 'alt' => 'Portrait']);
});

it('stores alt text, caption and focus with the file', function () {
    $file = $this->upload('data.jpg', self::image(400, 300));
    $this->actingAsEditor();

    $item = $this
        ->api()
        ->post('media/update', ['id' => $file['id'], 'alt' => ' Smiling physio <b>', 'caption' => 'Clinic', 'focus_x' => 1.7, 'focus_y' => 0.25])
        ->assertOk()
        ->body['item'];

    expect($item['alt'])
        ->toBe('Smiling physio')
        ->and($item['caption'])
        ->toBe('Clinic')
        ->and($item['focus'])
        ->toBe([1.0, 0.25]);
});

it('searches the media library by name and alt text', function () {
    $this->upload('seaside.jpg', self::image(10, 10));
    $other = $this->upload('forest.jpg', self::image(10, 10));
    $this->container->get(MediaLibrary::class)->update($other['id'], ['alt' => 'Autumn seaside trees']);
    $this->actingAsEditor();

    $names = fn (string $q) => array_column($this->http->get('/_lapis/api/media', ['q' => $q])->body['items'], 'name');

    expect($names('sea'))->toBe(['forest.jpg', 'seaside.jpg'])->and($names('forest'))->toBe(['forest.jpg']);
});

it('returns the place\'s variant when an image is picked in the editor', function () {
    $file = $this->upload('chosen.jpg', self::image(1600, 1000));
    $this->actingAsEditor();

    $image = $this
        ->api()
        ->post('block', ['scope' => 'global', 'name' => 'hero', 'type' => 'image', 'value' => ['src' => $file['url'], 'alt' => ''], 'size' => '440x528'])
        ->assertOk()
        ->body['image'];

    expect($image['width'])->toBe(440)->and($image['srcset'])->toContain(' 2x');
});

it('reports storage use', function () {
    $this->useImage('images', 'card', $this->upload('stat.jpg', self::image(600, 400)), 'Card');
    $this->visit('/images');

    $this->console->call('media:stats')->assertSuccess()->assertContains('Variants')->assertContains('2 files');
    $this->console->call('media:regenerate')->assertSuccess()->assertContains('2 variants');
});

it('refuses an image too big for memory_limit with a clear message', function () {
    ImageProcessor::$availableOverride = 20 * 1024 * 1024; // 20 MB free

    try {
        $this->upload('large.jpg', self::image(2400, 1800)); // 4.3 MP: needs more than 20 MB
        $this->fail('The upload should have been refused');
    } catch (RuntimeException $exception) {
        expect($exception->getMessage())->toContain('too large for this server')->toContain('4.3 megapixels')->toContain('memory_limit');
    } finally {
        ImageProcessor::$availableOverride = 256 * 1024 * 1024;
    }
});

it('shows the original instead of crashing when a stored image no longer fits', function () {
    $file = $this->upload('old-large.jpg', self::image(2400, 1800));
    $this->useImage('images', 'wide', $file, 'Wide');

    ImageProcessor::$availableOverride = 20 * 1024 * 1024;

    try {
        expect($this->imageTag($this->visit('/images')->assertOk(), 'Wide')['src'])->toBe($file['url']);
    } finally {
        ImageProcessor::$availableOverride = 256 * 1024 * 1024;
    }
});

it('estimates what fits in memory', function () {
    ImageProcessor::$availableOverride = (256 * 1024 * 1024) - (4 * 1024 * 1024); // 256M limit, a web request with OPcache uses ~3 MB

    try {
        expect(ImageProcessor::fits(8064, 6048))
            ->toBeTrue() // 48 MP phone photo
            ->and(ImageProcessor::fits(12_000, 9000))
            ->toBeFalse() // 108 MP
            ->and(ImageProcessor::maxMegapixels())
            ->toBeGreaterThan(40.0);
    } finally {
        ImageProcessor::$availableOverride = 256 * 1024 * 1024;
    }

    expect(ImageProcessor::bytes('128M'))
        ->toBe(134_217_728)
        ->and(ImageProcessor::bytes('1G'))
        ->toBe(1_073_741_824)
        ->and(ImageProcessor::bytes('-1'))
        ->toBe(-1);
});

it('cleans uploaded SVGs again with media:clean-svg', function () {
    $file = $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>');
    $path = $this->paths->uploads($file['path']);

    // As if it had come through an older, more lenient sanitizer.
    file_put_contents(
        $path,
        data: '<svg xmlns="http://www.w3.org/2000/svg"><x:meta xmlns:x="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=https://evil.example/"/><rect width="1" height="1"/></svg>',
    );
    $broken = $this->upload('broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
    file_put_contents($this->paths->uploads($broken['path']), data: '<html><script>alert(1)</script></html>');

    $this->console->call('media:clean-svg --dry-run')->assertContains('would change')->assertContains('not a safe SVG');
    expect(file_get_contents($path))->toContain('evil.example');

    $this->console->call('media:clean-svg')->assertContains('cleaned');
    expect(file_get_contents($path))->not->toContain('evil.example')->toContain('<rect width="1" height="1"/>');

    // A second run has nothing to do with the cleaned file.
    $this->console->call('media:clean-svg')->assertDoesNotContain("cleaned: /uploads/{$file['path']}");
});

it('keeps _og images and removes all orphans with media:prune --orphans', function () {
    $ogDir = $this->paths->uploads('_og');
    mkdir($ogDir, permissions: 0o755, recursive: true);
    $ogFile = "{$ogDir}/keep.png";
    file_put_contents($ogFile, self::image(20, 20, 'png'));

    $orphan = $this->paths->uploads('orphan.jpg');
    file_put_contents($orphan, self::image(20, 20));

    $this->console->call('media:prune --orphans')->assertSuccess();

    expect($ogFile)->toBeFile()->and($orphan)->not->toBeFile();
});

it('never produces a zero-width resize on extreme aspect ratios', function () {
    $processor = $this->container->get(ImageProcessor::class);
    $resized = $processor->resize($processor->canvas(100, 10, '#ffffff'), new Lapis\Media\ImageSize(1, 50, 'cover'));

    expect($resized->width())->toBeGreaterThanOrEqual(1)->and($resized->height())->toBeGreaterThanOrEqual(1);
});
