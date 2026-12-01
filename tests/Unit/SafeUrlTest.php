<?php

declare(strict_types=1);

use Lapis\Support\SafeUrl;

it('accepts only safe urls', function (string $url, bool $safe) {
    expect(SafeUrl::isSafe($url))->toBe($safe);
})->with([
    ['/about-us',                              true],
    ['https://example.com',                    true],
    ['mailto:a@b.hu',                          true],
    ['tel:+3612345',                           true],
    ['#services',                              true],
    ['javascript:alert(1)',                    false],
    ['data:text/html;base64,AA',               false],
    ['//evil.example',                         false],
    ['/\\evil.example',                        false],
    ['\\\\evil.example',                       false],
    ["https://example.com\r\nSet-Cookie: a=1", false],
    ["https://example.com\0",                  false],
]);

it('normalizes addresses for storing', function (mixed $url, ?string $clean) {
    expect(SafeUrl::normalize($url))->toBe($clean);
})->with([
    [' /about ', '/about'],
    ['', ''],
    ["java\tscript:alert(1)", null],
    [['/a'], null],
    [null, null],
]);
