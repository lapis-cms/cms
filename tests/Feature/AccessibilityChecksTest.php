<?php

declare(strict_types=1);

use Lapis\Seo\AccessibilityChecker;
use Lapis\Seo\Contrast;

/** @var Closure(list<array{id: string, category: string, status: string, message: string, hint: ?string, details: list<string>}>, string): array{id: string, category: string, status: string, message: string, hint: ?string, details: list<string>} $checkById */
$checkById = static function (array $checks, string $id): array {
    foreach ($checks as $check) {
        if ($id === $check['id']) {
            return $check;
        }
    }

    throw new RuntimeException("Missing check: {$id}");
};

it('calculates WCAG 2.1 contrast ratios accurately', function () {
    expect(Contrast::ratio('#000000', '#ffffff'))
        ->toEqualWithDelta(21.0, 0.01)
        ->and(Contrast::ratio('#fff', '#fff'))
        ->toEqualWithDelta(1.0, 0.01)
        ->and(Contrast::ratio('#999', '#fff'))
        ->toBeLessThan(Contrast::AA_NORMAL)
        ->and(Contrast::ratio('#111', '#fff'))
        ->toBeGreaterThanOrEqual(Contrast::AA_NORMAL)
        ->and(Contrast::passes('#999', '#fff'))
        ->toBeFalse()
        ->and(Contrast::passes('#111', '#fff'))
        ->toBeTrue()
        ->and(Contrast::ratio('rgb(0, 0, 0)', 'white'))
        ->toEqualWithDelta(21.0, 0.01)
        ->and(Contrast::ratio('transparent', '#fff'))
        ->toBeNull();
});

it('passes all accessibility checks on clean, accessible HTML', function () {
    $checker = $this->container->get(AccessibilityChecker::class);
    $html = <<<'HTML'
    <!doctype html>
    <html lang="en">
    <head><title>Accessible page</title></head>
    <body>
        <main>
            <h1>Welcome</h1>
            <h2>About us</h2>
            <p style="color: #111; background-color: #fff;">High contrast paragraph.</p>
            <img src="/hero.jpg" alt="Team working in the studio">
            <img src="/divider.svg" alt="">
            <a href="/contact">Contact us</a>
            <a href="/home" aria-label="Home"><svg></svg></a>
            <a href="/logo"><img src="/logo.png" alt="Acme logo"></a>
            <button type="button" title="Close dialog">×</button>
            <form>
                <input type="hidden" name="csrf" value="abc">
                <label for="email">Email</label>
                <input id="email" type="email" name="email">
                <label>Message <textarea name="message"></textarea></label>
                <select aria-label="Topic"><option>Support</option></select>
                <input type="submit" value="Send">
                <input type="button" value="Preview">
                <input type="reset" value="Reset">
            </form>
        </main>
        <div id="lapis-editor">
            <img src="/toolbar.png">
            <button></button>
        </div>
    </body>
    </html>
    HTML;

    $checks = $checker->analyze($html, []);

    expect($checks)->toHaveCount(7);

    foreach ($checks as $check) {
        expect($check['category'])
            ->toBe('accessibility')
            ->and($check['status'])
            ->toBe('ok', "{$check['id']}: {$check['message']}");
    }
});

it('flags missing html lang attribute', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);
    $checks = $checker->analyze('<!doctype html><html><body><main><h1>Hello</h1></main></body></html>', []);

    expect($checkById($checks, id: 'html-lang')['status'])
        ->toBe('bad')
        ->and($checkById($checks, id: 'html-lang')['hint'])
        ->not->toBeNull();
});

it('flags missing alt attributes and warns on filename-like alt text', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);

    $missingAlt = $checker->analyze('<!doctype html><html lang="en"><body><main><img src="/a.jpg"></main></body></html>', []);
    expect($checkById($missingAlt, id: 'image-alt')['status'])->toBe('bad');

    $filenameAlt = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><img src="/a.jpg" alt="IMG_1234.jpg"><img src="/b.webp" alt="hero-banner.webp"></main></body></html>',
        [],
    );
    $imageCheck = $checkById($filenameAlt, id: 'image-alt');
    expect($imageCheck['status'])
        ->toBe('warn')
        ->and($imageCheck['details'])
        ->toContain('IMG_1234.jpg', 'hero-banner.webp');
});

it('flags empty headings and warns on skipped heading levels', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);

    $skipped = $checker->analyze('<!doctype html><html lang="en"><body><main><h1>Title</h1><h3>Skipped</h3></main></body></html>', []);
    expect($checkById($skipped, id: 'heading-hierarchy')['status'])
        ->toBe('warn')
        ->and($checkById($skipped, id: 'heading-hierarchy')['details'])
        ->toContain('h1 -> h3');

    $empty = $checker->analyze('<!doctype html><html lang="en"><body><main><h1>Title</h1><h2>   </h2></main></body></html>', []);
    expect($checkById($empty, id: 'heading-hierarchy')['status'])->toBe('bad');
});

it('flags empty links and buttons without an accessible name', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);
    $checks = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><a href="/x"></a><button type="button"><span></span></button></main></body></html>',
        [],
    );

    expect($checkById($checks, id: 'empty-interactive')['status'])->toBe('bad');
});

it('flags unlabelled form inputs, selects and textareas', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);
    $checks = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><form><input type="text" name="q"><select name="c"></select><textarea name="m"></textarea></form></main></body></html>',
        [],
    );

    expect($checkById($checks, id: 'form-labels')['status'])->toBe('bad');
});

it('warns when no main landmark is present and accepts role="main"', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);

    $missing = $checker->analyze('<!doctype html><html lang="en"><body><div><h1>Hello</h1></div></body></html>', []);
    expect($checkById($missing, id: 'main-landmark')['status'])->toBe('warn');

    $roleMain = $checker->analyze('<!doctype html><html lang="en"><body><div role="main"><h1>Hello</h1></div></body></html>', []);
    expect($checkById($roleMain, id: 'main-landmark')['status'])->toBe('ok');
});

it('flags low-contrast inline styles and site color setting pairs', function () use ($checkById) {
    $checker = $this->container->get(AccessibilityChecker::class);

    $lowInline = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><p style="color: #999; background-color: #fff;">Low contrast</p></main></body></html>',
        [],
    );
    expect($checkById($lowInline, id: 'color-contrast')['status'])
        ->toBe('bad')
        ->and($checkById($lowInline, id: 'color-contrast')['details'][0])
        ->toContain('#999 / #fff');

    $highInline = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><p style="color: #111; background: #fff;">High contrast</p></main></body></html>',
        [],
    );
    expect($checkById($highInline, id: 'color-contrast')['status'])->toBe('ok');

    $lowSiteColors = $checker->analyze(
        '<!doctype html><html lang="en"><body><main><h1>Hello</h1></main></body></html>',
        ['background_color' => '#ffffff', 'text_color' => '#aaaaaa'],
    );
    expect($checkById($lowSiteColors, id: 'color-contrast')['status'])
        ->toBe('bad')
        ->and($checkById($lowSiteColors, id: 'color-contrast')['details'][0])
        ->toContain('text_color');
});

it('returns accessibility checks from the SEO API endpoint', function () {
    $this->page('about-us', 'About us');
    $this->actingAsEditor();

    $response = $this->http->get('/_lapis/api/seo?path=/about-us')->assertOk();
    $checks = $response->body['accessibilityChecks'] ?? null;

    expect($checks)
        ->toBeArray()
        ->toHaveCount(7)
        ->and(array_column($checks, 'id'))
        ->toBe([
            'html-lang',
            'image-alt',
            'heading-hierarchy',
            'empty-interactive',
            'form-labels',
            'color-contrast',
            'main-landmark',
        ])
        ->and(array_unique(array_column($checks, 'category')))
        ->toBe(['accessibility']);
});
