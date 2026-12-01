<?php

declare(strict_types=1);


use Lapis\Middleware\Cache;
use Lapis\Middleware\RateLimit;
use Tempest\Http\Request;

return [
    fn (Request $request, Closure $next) => $next($request)->addHeader('X-Fixture-Root', 'yes'),

    // Only for single paths below this folder.
    'time' => new Cache(enabled: false),
    'fresh' => new Cache(ttl: 60),
    'language' => new Cache(bypassCookies: ['lang']),
    'limited' => [new RateLimit(max: 3, seconds: 60)],
];
