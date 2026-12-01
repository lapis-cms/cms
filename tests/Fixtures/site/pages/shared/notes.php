<?php

declare(strict_types=1);

use Lapis\Routing\Get;
use Lapis\Routing\Post;
use Lapis\Routing\Put;
use Tempest\Http\Request;

// Called with fetch() from the origins listed in _middleware.php.
$list = #[Get] fn () => ['notes' => ['first']];
$add = #[Post] fn (Request $request) => ['added' => $request->body['text'] ?? null];
$replace = #[Put] fn () => ['replaced' => true];

return [$list, $add, $replace];
