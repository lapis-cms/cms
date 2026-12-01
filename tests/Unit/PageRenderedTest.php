<?php

declare(strict_types=1);

use Lapis\Content\Page;
use Lapis\Events\PageRendered;

it('puts HTML before the first </head> and the last </body>', function () {
    $event = new PageRendered(Page::virtual('about'), '<html><head><title>x</title></head><body><script>const s = "</head></body>";</script></body></html>');

    $event->addToHead('<style></style>');
    $event->addToBody('<p>banner</p>');

    expect($event->html)->toBe('<html><head><title>x</title><style></style></head><body><script>const s = "</head></body>";</script><p>banner</p></body></html>');
});

it('adds to the end of a page without </body>, and nothing to one without </head>', function () {
    $event = new PageRendered(Page::virtual('about'), '<p>bare</p>');

    $event->addToHead('<style></style>');
    $event->addToBody('<script></script>');

    expect($event->html)->toBe('<p>bare</p><script></script>');
});
