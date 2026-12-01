<?php

declare(strict_types=1);

it('stores images with their dimensions', function () {
    $file = $this->upload('Summer Photo.PNG');

    expect($file['mime'])
        ->toBe('image/png')
        ->and($file['width'])
        ->toBe(1)
        ->and($file['url'])
        ->toMatch('#^/uploads/\d{4}/\d{2}/summer-photo-[0-9a-f]{6}\.png$#');

    $this->http->get($file['url'])->assertOk();
});

it('rejects disallowed extensions', function (string $name) {
    $this->upload($name, '<?php echo 1;');
})->with(['shell.php', 'page.html', 'x.phtml', 'noext'])->throws(RuntimeException::class);

it('rejects files whose content does not match the extension', function () {
    $this->upload('image.png', '<?php echo 1;');
})->throws(RuntimeException::class, 'does not match');

it('sanitizes svg uploads', function () {
    $file = $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="1"/></svg>');

    $stored = (string) file_get_contents($this->paths->uploads(substr($file['url'], strlen('/uploads/'))));

    expect($stored)->not->toContain('alert')->toContain('<rect width="1"/>');
});

it('serves svg uploads with a locking CSP', function () {
    $file = $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1"/></svg>');

    $this->assertHeaderContains($this->http->get($file['url']), 'Content-Security-Policy', "default-src 'none'");
});

it('lists uploads in the media library for editors', function () {
    $this->upload('a.png');
    $this->actingAsEditor();

    $items = $this->http->get('/_lapis/api/media')->assertOk()->body['items'];

    expect($items)->toHaveCount(1)->and($items[0]['name'])->toBe('a.png');
});
