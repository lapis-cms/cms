<?php

declare(strict_types=1);


use Lapis\Routing\CrossSite;
use Lapis\Routing\Post;
use Tempest\Http\Request;

// Called by other servers: #[CrossSite]. Check a signature in real code.
return #[Post, CrossSite] fn (string $source, Request $request): array => ['received' => $source, 'event' => $request->body['event'] ?? null];
