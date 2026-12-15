<?php

declare(strict_types=1);

/*
 * Help for editors: `help="…"` on blocks (editors only), the agency's help.md
 * (Markdown, sanitized) in the editor's state, and the Help panel's texts.
 */

/** The editor's state (the JSON in the page) of a response. */
$state = static function (string $html): array {
    preg_match('#<script type="application/json" id="lapis-state">(.*?)</script>#s', $html, $m);

    return json_decode($m[1], associative: true, flags: JSON_THROW_ON_ERROR);
};

it('keeps help out of the public HTML', function () {
    $html = (string) $this->visit('/')->assertOk()->body;

    expect($html)
        ->not->toContain('data-lapis-help')
        ->not->toContain('One short sentence')
        ->not->toContain(' help=');
});

it('gives editors the help of a block, escaped', function () {
    $this->actingAsEditor();

    $html = (string) $this->visit('/')->assertOk()->body;

    expect($html)
        ->toContain('data-lapis-help="One short sentence, no &lt;b&gt;bold&lt;/b&gt; &amp; no fuss"')
        ->not->toContain('<b>bold</b>')
        ->not->toContain(' help=');
});

it('puts the agency\'s help.md in the state as sanitized HTML, for editors only', function () use ($state) {
    $file = $this->paths->root('help.md');
    file_put_contents($file, data: "# Guide\n\nCall **us**.\n\n<script>alert(1)</script>\n\n[bad](javascript:alert(1))\n");

    try {
        expect((string) $this->visit('/')->body)->not->toContain('Call');

        $this->actingAsEditor();
        $help = $state((string) $this->visit('/')->body)['help'];

        expect($help)
            ->toContain('<strong>us</strong>')
            ->not->toContain('<script')
            ->not->toContain('javascript:');
    } finally {
        unlink($file);
    }
});

it('has no help in the state without a help file', function () use ($state) {
    $this->actingAsEditor();

    expect($state((string) $this->visit('/')->body)['help'])->toBeNull();
});

it('ships the Help panel\'s texts in English and Hungarian', function () {
    foreach (['help', 'help_title', 'shortcuts', 'shortcut_help', 'shortcut_undo', 'shortcut_redo', 'tip_welcome', 'tip_dismiss'] as $key) {
        expect(Tempest\Intl\translate_locale(Tempest\Intl\Locale::HUNGARIAN, key: "lapis.editor.{$key}"))
            ->not->toBe("lapis.editor.{$key}")->and(Tempest\Intl\translate_locale(Tempest\Intl\Locale::ENGLISH, key: "lapis.editor.{$key}"))
            ->not->toBe("lapis.editor.{$key}");
    }
});
