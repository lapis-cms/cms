<?php

declare(strict_types=1);

use Lapis\Assets\AssetMapper;
use Lapis\Content\PageRepository;
use Lapis\Http\EditorController;
use Lapis\Settings\Fields\Color;
use Lapis\Settings\Fields\Rows;
use Lapis\Settings\Fields\Select;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Toggle;
use Lapis\Settings\Fields\Url;

it('normalizes page paths', function (string $in, string $out) {
    expect(PageRepository::normalizePath($in))->toBe($out);
})->with([
    ['/About us/',       'about-us'],
    ['blog//First post', 'blog/first-post'],
    ['  ',               ''],
    ['a/../b',           'a/b'],
]);

it('slugifies Hungarian text', function () {
    expect(PageRepository::slugify('Crème brûlée à Zürich!'))->toBe('creme-brulee-a-zurich');
});

it('only redirects to local paths after login', function (mixed $to, string $expected) {
    expect(EditorController::safeRedirect($to))->toBe($expected);
})->with([
    ['/blog', '/blog'],
    ['//evil.example', '/'],
    ['https://evil.example', '/'],
    ['/\\evil.example', '/'],
    [null, '/'],
    [['/x'], '/'],
]);

it('normalizes setting values by field type', function () {
    expect(new Toggle('x')->normalize('1'))
        ->toBeTrue()
        ->and(new Color('x', default: '#000000')->normalize('red'))
        ->toBe('#000000')
        ->and(new Color('x')->normalize('#C2410C'))
        ->toBe('#C2410C')
        ->and(new Select('x', ['a' => 'A'], default: 'a')->normalize('b'))
        ->toBe('a')
        ->and(new Text('x')->normalize('  hello  '))
        ->toBe('hello')
        ->and(new Rows('x', fields: ['label' => new Text('L'), 'url' => new Url('U')])->normalize([['label' => ' A ', 'extra' => 1], 'junk']))
        ->toBe([['label' => 'A', 'url' => null]]);
});

it('resolves relative asset paths without escaping /assets', function (string $in, ?string $out) {
    expect(AssetMapper::normalize($in))->toBe($out);
})->with([
    ['css/../fonts/a.woff2', 'fonts/a.woff2'],
    ['./js/app.js',          'js/app.js'],
    ['../secret',            null],
]);

it('checks settings by the shared value rules, falling back to the default', function (Lapis\Settings\Field $field, mixed $in, mixed $out) {
    expect($field->normalize($in))->toBe($out);
})->with([
    'e-mail: valid' => [new Lapis\Settings\Fields\Email('E-mail'), ' info@example.com ', 'info@example.com'],
    'e-mail: not one' => [new Lapis\Settings\Fields\Email('E-mail', default: 'hello@example.com'), 'nonsense', 'hello@example.com'],
    'text: one line' => [new Text('Name'), "Morzsa  \n Bakery ", 'Morzsa Bakery'],
    'text: cleared' => [new Text('Name', default: 'Lapis'), null, null],
    'textarea: no \r' => [new Lapis\Settings\Fields\Textarea('Address'), "Main St 1\r\nBudapest", "Main St 1\nBudapest"],
    'color: 5 digits' => [new Color('Accent', default: '#c2410c'), '#12345', '#c2410c'],
]);

it('rejects nested list fields inside Rows, including Menu', function () {
    new Rows('Outer', fields: ['nav' => new Lapis\Settings\Fields\Menu('Nav')]);
})->throws(Lapis\SiteCodeWasInvalid::class);

it('skips empty sanitized attribute names in Html::attributes()', function () {
    expect(Lapis\Support\Html::attributes(['!!!' => 'x', 'data-ok' => 'yes']))->toBe(' data-ok="yes"');
});
