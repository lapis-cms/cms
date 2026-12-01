<?php

declare(strict_types=1);

use Lapis\Support\SvgSanitizer;

$svg = fn (string $inner, string $attrs = '') => "<svg xmlns=\"http://www.w3.org/2000/svg\" xmlns:xlink=\"http://www.w3.org/1999/xlink\"{$attrs}>{$inner}</svg>";

it('keeps harmless drawing', function () use ($svg) {
    $clean = SvgSanitizer::clean($svg('<defs><linearGradient id="g"/></defs><rect width="10" fill="url(#g)"/><use xlink:href="#g"/>'));

    expect($clean)->toContain('<rect width="10" fill="url(#g)"/>')->toContain('xlink:href="#g"');
});

it('removes scripts and active content', function (string $inner) use ($svg) {
    $clean = SvgSanitizer::clean($svg($inner));

    expect($clean)->not->toContain('alert')->not->toContain('evil');
})->with([
    '<script>alert(1)</script>',
    '<foreignObject><div>alert</div></foreignObject>',
    '<a href="javascript:alert(1)"><text>x</text></a>',
    '<use href="https://evil.example/x.svg#a"/>',
    '<circle fill="url(https://evil.example/x)"/>',
    '<style>@import "https://evil.example/x.css";</style>',
    '<set attributeName="href" to="javascript:alert(1)"/>',
    // Found missing from the earlier block-list version:
    '<x:meta xmlns:x="http://www.w3.org/1999/xhtml" http-equiv="refresh" content="0;url=https://evil.example/"/>',
    '<x:iframe xmlns:x="http://www.w3.org/1999/xhtml" srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;"/>',
    '<animateMotion><mpath href="#evil"/></animateMotion><animateTransform attributeName="transform" values="evil"/>',
    '<image href="https://evil.example/track.png"/>',
    '<image href="data:image/svg+xml;base64,PHN2Zz48c2NyaXB0PmFsZXJ0KDEpPC9zY3JpcHQ+PC9zdmc+"/>',
    '<rect style="fill:url(https://evil.example/x)"/>',
    '<rect style="background:\\75rl(https://evil.example/)"/>',
    '<a href="https://evil.example/"><text>click</text></a>',
    '<unknownelement>evil</unknownelement>',
    '<rect mask="url( \'https://evil.example/m\' )"/>',
    '<rect style="background-image: image-set(&quot;https://evil.example/leak&quot; 1x)"/>',
    '<style>rect { background: image-set("https://evil.example/leak" 1x); }</style>',
    '<style>@font-face { font-family: x; src: local("https://evil.example/f"); }</style>',
]);

it('removes child elements inside style tags', function () use ($svg) {
    $clean = SvgSanitizer::clean($svg('<style><g/>rect { fill: #000; }</style>'));

    expect($clean)->toContain('rect { fill: #000; }')->not->toContain('<g');
});

it('removes event handler attributes', function () use ($svg) {
    expect(SvgSanitizer::clean($svg('<rect onmouseover="alert(1)"/>', attrs: ' onload="alert(1)"')))->not->toContain('alert');
});

it('rejects entities (XXE)', function () {
    SvgSanitizer::clean('<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg>&x;</svg>');
})->throws(RuntimeException::class);

it('rejects non-svg documents', function () {
    SvgSanitizer::clean('<html><body>x</body></html>');
})->throws(RuntimeException::class);

it('keeps an Inkscape drawing, without the editor metadata', function () {
    $file =
        '<svg xmlns="http://www.w3.org/2000/svg" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" xmlns:sodipodi="http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd" viewBox="0 0 10 10" sodipodi:docname="logo.svg">'
        . '<sodipodi:namedview pagecolor="#fff"/><metadata><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#"/></metadata>'
        . '<g inkscape:label="Layer 1" inkscape:groupmode="layer"><path d="M0 0h10v10z" style="fill:#c00;stroke:none" transform="rotate(5)"/>'
        . '<text x="1" y="9" font-family="Georgia" xml:space="preserve">Hi</text></g></svg>';

    $clean = SvgSanitizer::clean($file);

    expect($clean)
        ->toContain('viewBox="0 0 10 10"')
        ->toContain('<path d="M0 0h10v10z" style="fill:#c00;stroke:none" transform="rotate(5)"/>')
        ->toContain('xml:space="preserve">Hi</text>')
        ->not->toContain('namedview')
        ->not->toContain('inkscape:label')
        ->not->toContain('rdf:RDF')
        ->not->toContain('docname');
});

it('keeps gradients, masks, filters and embedded raster images', function () use ($svg) {
    $png = 'data:image/png;base64,iVBORw0KGgo=';
    $defs = '<defs><radialGradient id="r"><stop offset="0" stop-color="#fff"/></radialGradient><filter id="f"><feGaussianBlur stdDeviation="2"/></filter><mask id="m"><rect fill="#fff"/></mask></defs>';
    $clean = SvgSanitizer::clean($svg("{$defs}<circle r=\"5\" fill=\"url('#r')\" filter=\"url(#f)\" mask=\"url(#m)\"/><image href=\"{$png}\" width=\"4\" height=\"4\"/>"));

    expect($clean)
        ->toContain('stdDeviation="2"')
        ->toContain("fill=\"url('#r')\"")
        ->toContain('mask="url(#m)"')
        ->toContain("href=\"{$png}\"");
});

it('adds the SVG namespace to a file without one', function () {
    expect(SvgSanitizer::clean('<svg viewBox="0 0 1 1"><rect width="1" height="1"/></svg>'))->toContain('xmlns="http://www.w3.org/2000/svg"');
});
