<?php

declare(strict_types=1);

namespace Lapis\Auth;

use function chr;
use function ord;
use function preg_replace;
use function rtrim;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;

/**
 * @internal RFC 4648 Base32 (A-Z, 2-7): how authenticator apps take a TOTP secret.
 */
final class Base32
{
    /** The 32 digits. */
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Binary to Base32 text, without padding. */
    public static function encode(string $bytes): string
    {
        $bits = 0;
        $value = 0;
        $out = '';

        for ($i = 0, $length = strlen($bytes); $i < $length; $i++) {
            $value = ($value << 8) | ord($bytes[$i]);
            $bits += 8;

            while ($bits >= 5) {
                $out .= substr(self::ALPHABET, ($value >> ($bits - 5)) & 31, length: 1);
                $bits -= 5;
            }

            $value &= (1 << $bits) - 1;
        }

        return 0 === $bits ? $out : $out . substr(self::ALPHABET, ($value << (5 - $bits)) & 31, length: 1);
    }

    /** Base32 text (any case, spaces, dashes and padding allowed) to binary; null when it holds anything else. */
    public static function decode(string $text): ?string
    {
        $text = strtoupper(rtrim((string) preg_replace('/[\s-]+/', replacement: '', subject: $text), characters: '='));
        $bits = 0;
        $value = 0;
        $out = '';

        for ($i = 0, $length = strlen($text); $i < $length; $i++) {
            $digit = strpos(self::ALPHABET, $text[$i]);

            if (false === $digit) {
                return null;
            }

            $value = ($value << 5) | $digit;
            $bits += 5;

            if ($bits >= 8) {
                $out .= chr(($value >> ($bits - 8)) & 255);
                $bits -= 8;
                $value &= (1 << $bits) - 1;
            }
        }

        return $out;
    }
}
