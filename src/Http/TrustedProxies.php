<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\SiteCodeWasInvalid;
use Tempest\Http\Ip\TrustedProxiesConfig;

use function array_push;
use function ctype_digit;
use function explode;
use function filter_var;
use function strtolower;
use function Tempest\env;
use function trim;

use const FILTER_FLAG_IPV6;
use const FILTER_VALIDATE_IP;

/** The proxies whose forwarding headers are believed (TRUSTED_PROXIES / LapisConfig::$trustedProxies). */
final class TrustedProxies
{
    /**
     * Checks the entries: an IP, an IPv4/IPv6 CIDR range, 'private' (the app's own network) or '*'.
     *
     * @param array<array-key, mixed>|null $entries null: the comma-separated TRUSTED_PROXIES of .env
     *
     * @return list<string>
     *
     * @throws SiteCodeWasInvalid an entry that is none of those
     */
    public static function parse(?array $entries): array
    {
        $entries ??= explode(',', (string) env('TRUSTED_PROXIES', default: ''));
        $proxies = [];

        /** @var mixed $entry */
        foreach ($entries as $entry) {
            $entry = trim((string) $entry);

            if ('' === $entry) {
                continue;
            }

            if ('private' === strtolower($entry)) {
                array_push($proxies, ...TrustedProxiesConfig::PRIVATE_RANGES);

                continue;
            }

            if ('*' !== $entry && ! self::isRange($entry)) {
                throw new SiteCodeWasInvalid("trustedProxies / TRUSTED_PROXIES '{$entry}': use an IP, a CIDR range (10.0.0.0/8), 'private' or '*'.");
            }

            $proxies[] = $entry;
        }

        return $proxies;
    }

    /** @pure */
    private static function isRange(string $entry): bool
    {
        [$address, $bits] = [...explode('/', $entry, limit: 2), null];

        if (false === filter_var($address, FILTER_VALIDATE_IP)) {
            return false;
        }

        $max = false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? 32 : 128;

        return null === $bits || ctype_digit($bits) && (int) $bits <= $max;
    }
}
