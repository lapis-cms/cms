<?php

declare(strict_types=1);

use Lapis\Routing\ApiKey;
use Lapis\Routing\Get;
use Lapis\Routing\Post;
use Tempest\Http\Request;

// Called with a key (GET), or also by this site's own pages with browser: true (POST).
$list = #[Get, ApiKey('SHOP_API_KEY')] fn () => ['items' => ['apple']];
$create = #[Post, ApiKey('SHOP_API_KEY', browser: true)] fn (Request $request) => ['ok' => true, 'name' => $request->body['name'] ?? null];

return [$list, $create];
