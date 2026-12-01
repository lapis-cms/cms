<?php

declare(strict_types=1);

use Lapis\Support\HtmlSanitizer;

it('keeps allowed formatting', function () {
    expect(HtmlSanitizer::clean('<p>Hello <strong>world</strong> <em>!</em></p>'))
        ->toBe('<p>Hello <strong>world</strong> <em>!</em></p>');
});

it('drops scripts and dangerous elements with their content', function (string $html) {
    expect(HtmlSanitizer::clean("<p>a</p>{$html}"))->toBe('<p>a</p>');
})->with([
    '<script>alert(1)</script>',
    '<style>p{}</style>',
    '<iframe src="https://x"></iframe>',
    '<svg><circle/></svg>',
    '<form><input></form>',
]);

it('removes event handlers and style attributes', function () {
    $clean = HtmlSanitizer::clean('<p onclick="x()" style="color:red">a</p>');

    expect($clean)->not->toContain('onclick')->not->toContain('style');
});

it('neutralizes javascript: links', function (string $href) {
    expect(HtmlSanitizer::clean("<p><a href=\"{$href}\">x</a></p>"))->not->toContain('javascript');
})->with(['javascript:alert(1)', 'JaVaScRiPt:alert(1)', ' javascript:alert(1)', "java\tscript:alert(1)"]);

it('renames legacy tags', function () {
    expect(HtmlSanitizer::clean('<b>a</b><i>b</i>'))->toContain('<strong>a</strong>')->toContain('<em>b</em>');
});

it('keeps a long text whole', function () {
    $long = str_repeat('<p>' . str_repeat('Lorem ipsum dolor sit amet. ', times: 40) . '</p>', times: 40);

    expect(strlen($long))->toBeGreaterThan(40_000)->and(HtmlSanitizer::clean($long))->toBe($long);
});

it('keeps an editor\'s own rel, and secures a link that opens a new tab', function () {
    expect(HtmlSanitizer::clean('<p><a href="/a" rel="nofollow">a</a></p>'))
        ->toBe('<p><a href="/a" rel="nofollow">a</a></p>')
        ->and(HtmlSanitizer::clean('<p><a href="https://x.example" target="_blank" rel="opener">x</a></p>'))
        ->toContain('rel="noopener noreferrer"')
        ->not
        ->toContain('rel="opener"')
        ->and(HtmlSanitizer::clean('<p><a href="https://x.example" target="_BLANK">x</a></p>'))
        ->toContain('rel="noopener noreferrer"');
});

it('unwraps unknown elements and keeps their text', function () {
    expect(HtmlSanitizer::clean('<p><span style="color:red">red <font>text</font></span></p>'))->toBe('<p>red text</p>');
});

it('turns the editor\'s headings and blocks into Lapis\'s', function () {
    expect(HtmlSanitizer::clean('<h1>Title</h1><div>Line</div><h6>Small</h6>'))->toBe('<h2>Title</h2><p>Line</p><h4>Small</h4>');
});

it('allows images only from safe addresses', function () {
    expect(HtmlSanitizer::clean('<p><img src="/uploads/a.jpg" alt="A"></p>'))
        ->toContain('src="/uploads/a.jpg"')
        ->and(HtmlSanitizer::clean('<p><img src="javascript:alert(1)" alt="A"></p>'))
        ->not->toContain('javascript')->and(HtmlSanitizer::clean('<p><img src="data:image/svg+xml;base64,PHN2Zz4=" alt="A"></p>'))
        ->not->toContain('data:');
});
