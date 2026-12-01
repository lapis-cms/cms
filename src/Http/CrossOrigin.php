<?php

declare(strict_types=1);

namespace Lapis\Http;

use Tempest\Container\Singleton;
use Tempest\Http\Request;

use function in_array;
use function rtrim;
use function strcasecmp;
use function strtolower;

/**
 * Per-request: the origin a Cors middleware listed as trusted, so page
 * functions let its requests through the cross-site check. Reset at the
 * start of every page request.
 */
#[Singleton]
final class CrossOrigin
{
    /** The origin a Cors middleware let through in this request. */
    private ?string $trusted = null;

    /** Lets an origin's cross-site request through (a Cors middleware decided so). */
    public function trust(string $origin): void
    {
        $this->trusted = $origin;
    }

    /** Whether this origin was let through. */
    public function trusts(?string $origin): bool
    {
        return null !== $this->trusted && null !== $origin && strcasecmp(rtrim($origin, characters: '/'), rtrim($this->trusted, characters: '/')) === 0;
    }

    /** Forgets it at the end of the request. */
    public function reset(): void
    {
        $this->trusted = null;
    }

    /**
     * Same rule as Tempest's cross-site protection: the browser says where the request came from.
     *
     * @pure
     */
    public static function sameSite(Request $request): bool
    {
        $site = strtolower((string) $request->headers->get('sec-fetch-site'));

        return in_array($site, ['same-origin', 'same-site', 'none'], strict: true);
    }
}
