<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\SiteCodeWasInvalid;
use Tempest\Support\Ip\IpAddress;

use function array_filter;
use function array_map;
use function array_values;
use function count;
use function ctype_digit;
use function explode;
use function filter_var;
use function is_string;
use function str_contains;
use function Tempest\env;
use function trim;

use const FILTER_VALIDATE_IP;

/** The editor's IP allow-list: addresses and CIDR ranges (matching is Tempest's IpAddress). */
final class IpAllowList
{
    /**
     * EDITOR_ALLOWED_IPS, comma separated.
     *
     * @return list<string>
     */
    public static function fromEnv(): array
    {
        $entries = array_map(trim(...), explode(',', (string) env('EDITOR_ALLOWED_IPS', default: '')));

        return array_values(array_filter($entries, static fn (string $entry): bool => '' !== $entry));
    }

    /**
     * Every entry is an IPv4/IPv6 address or a CIDR range with a valid prefix.
     *
     * @param list<string>|null $entries
     *
     * @throws SiteCodeWasInvalid
     */
    public static function validate(?array $entries): void
    {
        /** @var mixed $entry */
        foreach ($entries ?? [] as $entry) {
            $parts = is_string($entry) ? explode('/', $entry, limit: 2) : [];
            $max = str_contains($parts[0] ?? '', ':') ? 128 : 32;
            $prefix = $parts[1] ?? '0';
            $valid = [] !== $parts && false !== filter_var($parts[0], FILTER_VALIDATE_IP) && ctype_digit($prefix) && (int) $prefix <= $max;

            if (! $valid) {
                $shown = is_string($entry) ? "'{$entry}'" : 'an entry';

                throw new SiteCodeWasInvalid("editorAllowedIps / EDITOR_ALLOWED_IPS: {$shown} is not an IPv4/IPv6 address or CIDR range (e.g. 10.0.0.0/8, 2001:db8::/32).");
            }
        }
    }

    /**
     * Whether the client may use the editor: always without a list; with one, only a known IP on it.
     *
     * @param list<string>|null $entries
     */
    public static function allows(?array $entries, ?IpAddress $ip): bool
    {
        if (null === $entries || 0 === count($entries)) {
            return true;
        }

        return $ip?->matchesAny($entries) ?? false;
    }
}
