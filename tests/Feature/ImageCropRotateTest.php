<?php

declare(strict_types=1);

use Lapis\Content\BuiltInBlock;
use Lapis\Media\ImageSize;
use Lapis\Media\Placement;
use Lapis\Media\Variants;

/*
 * Crop and rotation per placement: kept in the image block's value, applied
 * to the variant, never to the upload.
 */

beforeEach(function () {
    // Which of self::image()'s four quarter colors (red, blue / green, yellow) a variant's pixel is, lossy WebP or not.
    $this->quarterAt = function (string $url, int $x, int $y): int {
        $image = imagecreatefromstring((string) file_get_contents($this->paths->uploads(rawurldecode(substr($url, strlen('/uploads/'))))));
        $rgb = imagecolorat($image, $x, $y);
        $distance = static fn (int $c): int => abs((($rgb >> 16) & 0xff) - (($c >> 16) & 0xff)) + abs((($rgb >> 8) & 0xff) - (($c >> 8) & 0xff)) + abs(($rgb & 0xff) - ($c & 0xff));
        $quarters = [0xc0_392b, 0x29_80b9, 0x27_ae60, 0xf1_c40f];
        usort($quarters, static fn (int $a, int $b): int => $distance($a) <=> $distance($b));

        return $quarters[0];
    };
});

it('rotates 90° clockwise: a 200×100 PNG becomes 100×200, its bottom left corner on top', function () {
    $file = $this->upload('wide.png', self::image(200, 100, 'png'));
    $this->page('images')->withBlocks(['free' => ['type' => 'image', 'value' => ['src' => $file['url'], 'alt' => 'Free', 'rotate' => 90]]]);

    $img = $this->imageTag($this->visit('/images')->assertOk(), 'Free');

    expect($this->variantSize($img['src']))
        ->toBe([100, 200])
        ->and([$img['width'], $img['height']])
        ->toBe(['100', '200'])
        ->and($img['src'])
        ->toContain('-r90-');

    // The quarters were red, blue / green, yellow: clockwise, green comes to the top left, red to the top right.
    expect(($this->quarterAt)($img['src'], x: 5, y: 5))
        ->toBe(0x27_ae60)
        ->and(($this->quarterAt)($img['src'], x: 95, y: 5))
        ->toBe(0xc0_392b)
        ->and(($this->quarterAt)($img['src'], x: 95, y: 195))
        ->toBe(0x29_80b9);
});

it('crops the middle half of a 200×100 image to 100×50', function () {
    $file = $this->upload('wide.png', self::image(200, 100, 'png'));
    $crop = ['x' => 0.25, 'y' => 0.25, 'w' => 0.5, 'h' => 0.5];
    $this->page('images')->withBlocks(['free' => ['type' => 'image', 'value' => ['src' => $file['url'], 'alt' => 'Free', 'crop' => $crop]]]);

    $img = $this->imageTag($this->visit('/images')->assertOk(), 'Free');

    expect($this->variantSize($img['src']))
        ->toBe([100, 50])
        ->and([$img['width'], $img['height']])
        ->toBe(['100', '50'])
        ->and($img['src'])
        ->toContain('-c250-250-500-500-')
        // The top left of the crop is the original's red quarter, its bottom right the yellow one.
        ->and(($this->quarterAt)($img['src'], x: 3, y: 3))
        ->toBe(0xc0_392b)
        ->and(($this->quarterAt)($img['src'], x: 96, y: 46))
        ->toBe(0xf1_c40f);
});

it('gives each placement of the same upload its own variant and leaves the upload alone', function () {
    $file = $this->upload('shared.jpg', self::image(800, 600));
    $original = $this->paths->uploads($file['path']);
    $hash = md5_file($original);
    $variants = $this->container->get(Variants::class);
    $size = new ImageSize(400, 300);

    $plain = $variants->sources($file['url'], $size);
    $one = $variants->sources($file['url'], $size, Placement::of(90, ['x' => 0.1, 'y' => 0.2, 'w' => 0.6, 'h' => 0.5]));
    $two = $variants->sources($file['url'], $size, Placement::of(180, ['x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 0.5]));

    expect([$plain['src'], $one['src'], $two['src']])
        ->toHaveCount(3)
        ->and(array_unique([$plain['src'], $one['src'], $two['src']]))
        ->toHaveCount(3)
        // Untouched images keep the names variants always had.
        ->and($plain['src'])
        ->not
        ->toMatch('/-r\d+|-c\d+/')
        ->and($one['src'])
        ->toContain('-r90-c100-200-600-500-')
        ->and($two['src'])
        ->toContain('-r180-c0-0-500-500-')
        ->and(md5_file($original))
        ->toBe($hash)
        ->and(getimagesize($original))
        ->toMatchArray([800, 600]);

    // The same placement again is the cached file.
    expect($variants->sources($file['url'], $size, Placement::of(90, ['x' => 0.1, 'y' => 0.2, 'w' => 0.6, 'h' => 0.5]))['src'])->toBe($one['src']);
});

it('cleans rotate and crop: quarter turns only, crops clamped to the image, the whole image dropped', function () {
    $clean = static fn (array $extra): array => BuiltInBlock::Image->clean(['src' => '/uploads/a.jpg', 'alt' => 'A', ...$extra]);

    expect($clean([]))
        ->toBe(['src' => '/uploads/a.jpg', 'alt' => 'A'])
        ->and($clean(['rotate' => -90]))
        ->toBe(['src' => '/uploads/a.jpg', 'alt' => 'A', 'rotate' => 270])
        ->and($clean(['rotate' => 450])['rotate'])
        ->toBe(90)
        ->and($clean(['rotate' => 45]))
        ->not->toHaveKey('rotate')->and($clean(['rotate' => 360, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]]))->toBe(['src' => '/uploads/a.jpg', 'alt' => 'A'])->and(
            $clean(['crop' => ['x' => -1, 'y' => 0.9, 'w' => 0.01, 'h' => 5]])['crop'],
        )->toBe(['x' => 0.0, 'y' => 0.9, 'w' => 0.05, 'h' => 0.1])->and($clean(['crop' => ['x' => 0.5, 'y' => 0.5, 'w' => 'wide', 'h' => 0.2]]))
        ->not->toHaveKey('crop')->and($clean(['crop' => 'evil']))
        ->not->toHaveKey('crop');
});

it('saves crop and rotation through the block API, cleaned, and shows the variant on the page', function () {
    $file = $this->upload('placed.png', self::image(200, 100, 'png'));
    $this->actingAsEditor();

    $response = $this
        ->api()
        ->post('block', [
            'scope' => 'path:images',
            'name' => 'free',
            'type' => 'image',
            'value' => ['src' => $file['url'], 'alt' => 'Free', 'rotate' => 90, 'crop' => ['x' => 0, 'y' => 0.5, 'w' => 2, 'h' => 0.5], 'extra' => 'dropped'],
        ])
        ->assertOk();

    // Turned to 100×200, then its bottom half: 100×100.
    expect($response->body['image']['src'])
        ->toContain('-r90-c0-500-1000-500-')
        ->and([$response->body['image']['width'], $response->body['image']['height']])
        ->toBe([100, 100]);

    $html = (string) $this->visit('/images')->assertOk()->body;
    $img = $this->imageTag($this->visit('/images'), 'Free');

    expect($img['src'])
        ->toBe($response->body['image']['src'])
        ->and([$img['width'], $img['height']])
        ->toBe(['100', '100'])
        // The editor starts from the stored value: the upload's src, not the variant's.
        ->and(json_decode($img['data-lapis-value'], associative: true))
        ->toEqual(['src' => $file['url'], 'alt' => 'Free', 'rotate' => 90, 'crop' => ['x' => 0, 'y' => 0.5, 'w' => 1, 'h' => 0.5]])
        ->and($html)
        ->not->toContain('dropped');

    $this
        ->api()
        ->post('block', ['scope' => $response->body['scope'], 'name' => 'free', 'type' => 'image', 'value' => ['src' => $file['url'], 'alt' => 'Free', 'rotate' => 33]])
        ->assertOk();

    expect($this->imageTag($this->visit('/images'), 'Free')['src'])->not->toContain('-r');
});

it('shows an SVG as it is, crop and rotation or not', function () {
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="200" height="100"><rect width="200" height="100" fill="#c0392b"/></svg>';
    $file = $this->upload('logo.svg', $svg);
    $this->page('images')->withBlocks([
        'free' => ['type' => 'image', 'value' => ['src' => $file['url'], 'alt' => 'Free', 'rotate' => 90, 'crop' => ['x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5]]],
    ]);

    expect($this->imageTag($this->visit('/images')->assertOk(), 'Free')['src'])->toBe($file['url']);
});
