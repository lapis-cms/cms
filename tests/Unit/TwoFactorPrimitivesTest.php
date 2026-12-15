<?php

declare(strict_types=1);

use Lapis\Auth\Base32;
use Lapis\Auth\Totp;
use Lapis\Support\QrCode;

/*
 * The two-factor building blocks, without a framework: Base32 (RFC 4648), HOTP
 * (RFC 4226), TOTP (RFC 6238) and the QR code an authenticator app scans.
 */

it('encodes and decodes Base32 like RFC 4648', function (string $plain, string $encoded) {
    expect(Base32::encode($plain))->toBe($encoded)->and(Base32::decode($encoded))->toBe($plain);
})->with([
    'empty' => ['', ''],
    'f' => ['f', 'MY'],
    'fo' => ['fo', 'MZXQ'],
    'foo' => ['foo', 'MZXW6'],
    'foob' => ['foob', 'MZXW6YQ'],
    'fooba' => ['fooba', 'MZXW6YTB'],
    'foobar' => ['foobar', 'MZXW6YTBOI'],
]);

it('reads Base32 as people type it: any case, spaces, dashes and padding', function () {
    expect(Base32::decode('mzxw 6ytb-oi======'))->toBe('foobar');
});

it('refuses text that is not Base32', function (string $text) {
    expect(Base32::decode($text))->toBeNull();
})->with(['digit 1' => 'MZXW1', 'digit 8' => 'MZXW8', 'symbol' => 'MZXW!']);

it('makes the HOTP codes of RFC 4226 appendix D', function () {
    $expected = ['755224', '287082', '359152', '969429', '338314', '254676', '287922', '162583', '399871', '520489'];

    foreach ($expected as $counter => $code) {
        expect(Totp::hotp('12345678901234567890', $counter))->toBe($code);
    }
});

it('makes the TOTP codes of RFC 6238 appendix B (SHA-1, last 6 of 8 digits)', function (int $time, string $code) {
    $secret = Base32::encode('12345678901234567890');

    expect(Totp::code($secret, $time))->toBe($code);
})->with([
    'time 59' => [59, '287082'],
    'time 1111111109' => [1_111_111_109, '081804'],
    'time 1111111111' => [1_111_111_111, '050471'],
    'time 1234567890' => [1_234_567_890, '005924'],
    'time 2000000000' => [2_000_000_000, '279037'],
    'time 20000000000' => [20_000_000_000, '353130'],
]);

it('accepts the current code and one step either side, no more (clock drift)', function () {
    $secret = Totp::generateSecret();
    $now = 1_800_000_000;
    $step = Totp::step($now);

    expect(Totp::verify($secret, Totp::code($secret, $now), $now))
        ->toBe($step)
        ->and(Totp::verify($secret, Totp::code($secret, $now - 30), $now))
        ->toBe($step - 1)
        ->and(Totp::verify($secret, Totp::code($secret, $now + 30), $now))
        ->toBe($step + 1)
        ->and(Totp::verify($secret, Totp::code($secret, $now - 60), $now))
        ->toBeNull()
        ->and(Totp::verify($secret, Totp::code($secret, $now + 60), $now))
        ->toBeNull();
});

it('rejects a step that was used already (replay), and older ones', function () {
    $secret = Totp::generateSecret();
    $now = 1_800_000_000;
    $step = Totp::step($now);
    $code = Totp::code($secret, $now);

    expect(Totp::verify($secret, $code, $now, after: $step))
        ->toBeNull()
        ->and(Totp::verify($secret, $code, $now, after: $step - 1))
        ->toBe($step)
        // Having used the next step, the current one's code is old.
        ->and(Totp::verify($secret, $code, $now, after: $step + 1))
        ->toBeNull();
});

it('takes the code as typed: spaces and dashes are ignored, anything else is wrong', function () {
    $secret = Totp::generateSecret();
    $now = 1_800_000_000;
    $code = Totp::code($secret, $now);
    $spaced = substr($code, offset: 0, length: 3) . ' ' . substr($code, offset: 3);

    expect(Totp::verify($secret, $spaced, $now))
        ->not
        ->toBeNull()
        ->and(Totp::verify($secret, "{$code}0", $now))
        ->toBeNull()
        ->and(Totp::verify($secret, substr($code, offset: 0, length: 5), $now))
        ->toBeNull()
        ->and(Totp::verify($secret, '', $now))
        ->toBeNull()
        ->and(Totp::verify('not base32!', $code, $now))
        ->toBeNull();
});

it('makes a 160 bit secret in Base32', function () {
    $secret = Totp::generateSecret();

    expect($secret)
        ->toMatch('/^[A-Z2-7]{32}$/')
        ->and(strlen((string) Base32::decode($secret)))
        ->toBe(20)
        ->and(Totp::generateSecret())
        ->not->toBe($secret);
});

it('builds the otpauth address authenticator apps read', function () {
    $uri = Totp::uri('JBSWY3DPEHPK3PXP', 'ada@example.com', 'My Site & Co');
    $parts = parse_url($uri);
    parse_str((string) $parts['query'], $query);

    expect($parts['scheme'])
        ->toBe('otpauth')
        ->and($parts['host'])
        ->toBe('totp')
        ->and(rawurldecode($parts['path']))
        ->toBe('/My Site & Co:ada@example.com')
        ->and($query)
        // @mago-expect lint:no-literal-password made-up test data, no real secret.
        ->toBe(['secret' => 'JBSWY3DPEHPK3PXP', 'issuer' => 'My Site & Co', 'algorithm' => 'SHA1', 'digits' => '6', 'period' => '30']);
});

it('makes a QR code as an SVG, with no external reference', function () {
    $svg = QrCode::svg('otpauth://totp/Lapis:ada@example.com?secret=JBSWY3DPEHPK3PXP', 'Scan me <now>');

    expect($svg)
        ->toStartWith('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ')
        ->toContain('<title>Scan me &lt;now&gt;</title>')
        ->toContain('<path d="M')
        ->not->toContain('href')
        ->not->toContain('<script')
        ->not->toContain('<image');
});

it('picks the smallest QR version that holds the text', function (int $bytes, int $modules) {
    expect(QrCode::matrix(str_repeat('a', $bytes)))->toHaveCount($modules);
})->with([
    'version 1 holds 17' => [17, 21],
    'version 2 from 18' => [18, 25],
    'version 2 holds 32' => [32, 25],
    'version 3 from 33' => [33, 29],
    'version 5 holds 106' => [106, 37],
    'version 7 needs version bits' => [150, 45],
    'version 10 holds 271' => [271, 57],
]);

it('draws the finder patterns, the timing lines and the dark module', function () {
    $m = QrCode::matrix('hello', mask: 0);
    $size = count($m);

    // The corners of the three finders are dark, the ring inside them light, the centre dark.
    foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as [$x, $y]) {
        expect($m[$y][$x])
            ->toBeTrue()
            ->and($m[$y + 1][$x + 1])
            ->toBeFalse()
            ->and($m[$y + 3][$x + 3])
            ->toBeTrue();
    }

    // Timing: alternating along row and column 6 between the finders.
    for ($i = 8; $i < ($size - 8); $i++) {
        expect($m[6][$i])
            ->toBe(0 === ($i % 2))
            ->and($m[$i][6])
            ->toBe(0 === ($i % 2));
    }

    expect($m[$size - 8][8])->toBeTrue();
});

it('writes the format information of level L and the mask, twice', function () {
    // The 15 bit string for level L (01) and mask 0 is 111011111000100.
    $m = QrCode::matrix('hello', mask: 0);
    $size = count($m);
    $bits = array_map(intval(...), str_split('111011111000100'));
    $first = [];

    foreach ([[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]] as [$x, $y]) {
        $first[] = $m[$y][$x] ? 1 : 0;
    }

    $second = [];

    for ($i = 0; $i < 8; $i++) {
        $second[] = $m[8][$size - 1 - $i] ? 1 : 0;
    }

    for ($i = 8; $i < 15; $i++) {
        $second[] = $m[$size - 15 + $i][8] ? 1 : 0;
    }

    // Bit i of the string is the i-th least significant one: the lists above run from bit 0 up.
    expect($first)->toBe(array_reverse($bits))->and($second)->toBe(array_reverse($bits));
});

it('makes the same code for the same text, and a different one for another', function () {
    expect(QrCode::svg('one'))->toBe(QrCode::svg('one'))->and(QrCode::svg('one'))->not->toBe(QrCode::svg('two'));
});

it('refuses a text that is too long', function () {
    QrCode::matrix(str_repeat('a', times: 272));
})->throws(InvalidArgumentException::class);
