<?php

declare(strict_types=1);

namespace Lapis\Auth;

use SensitiveParameter;

use function hash_equals;
use function hash_hmac;
use function http_build_query;
use function intdiv;
use function ord;
use function pack;
use function preg_replace;
use function random_bytes;
use function rawurlencode;
use function str_pad;
use function strlen;
use function substr;
use function unpack;

use const PHP_QUERY_RFC3986;
use const STR_PAD_LEFT;

/**
 * @internal Time based one-time passwords: RFC 6238 (TOTP) on RFC 4226 (HOTP).
 * HMAC-SHA1, 6 digits, 30 seconds: what every authenticator app does by default.
 */
final class Totp
{
    /** Seconds one code is current. */
    public const int PERIOD = 30;

    /** Digits of a code. */
    public const int DIGITS = 6;

    /** Steps before and after the current one still accepted (a clock that is off by up to 30 seconds). */
    public const int SKEW = 1;

    /** A new random secret, 160 bits as Base32 (RFC 4226's recommended length). */
    public static function generateSecret(): string
    {
        return Base32::encode(random_bytes(20));
    }

    /** The time step of a Unix time. */
    public static function step(int $time): int
    {
        return intdiv($time, self::PERIOD);
    }

    /** RFC 4226: the code of a counter, for a raw key. */
    public static function hotp(#[SensitiveParameter] string $key, int $counter, int $digits = self::DIGITS): string
    {
        $hash = hash_hmac('sha1', pack('J', $counter), $key, binary: true);
        $offset = ord($hash[19]) & 0x0F;
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('N', substr($hash, $offset, length: 4));
        $number = $unpacked[1] & 0x7FFF_FFFF;

        return str_pad((string) ($number % (10 ** $digits)), $digits, pad_string: '0', pad_type: STR_PAD_LEFT);
    }

    /** The code of a Base32 secret at a Unix time. */
    public static function code(#[SensitiveParameter] string $secret, int $time): string
    {
        return self::hotp(Base32::decode($secret) ?? '', self::step($time));
    }

    /**
     * The time step a code belongs to, within SKEW steps of the time, and later than $after
     * (the last step used: a code is good once); null when it matches none.
     */
    public static function verify(#[SensitiveParameter] string $secret, #[SensitiveParameter] string $code, int $time, int $after = -1): ?int
    {
        $code = (string) preg_replace('/\D/', replacement: '', subject: $code);
        $key = Base32::decode($secret);

        if (null === $key || self::DIGITS !== strlen($code)) {
            return null;
        }

        $current = self::step($time);
        $found = null;

        // Every step is compared, so the time taken does not tell which one matched.
        for ($step = $current - self::SKEW; $step <= ($current + self::SKEW); $step++) {
            $match = hash_equals(self::hotp($key, $step), $code);

            if ($match && $step > $after) {
                $found = $step;
            }
        }

        return $found;
    }

    /** The otpauth:// address an authenticator app's QR code holds (Google's key URI format). */
    public static function uri(#[SensitiveParameter] string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);

        return 'otpauth://totp/'
        . $label
        . '?'
        . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], encoding_type: PHP_QUERY_RFC3986);
    }
}
