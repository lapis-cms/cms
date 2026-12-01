<?php

declare(strict_types=1);

use Lapis\Routing\Query;
use Tempest\Http\Request;

// QUERY: a search with its filters in the body.
return #[Query] fn (Request $request) => [
    'results' => array_values(array_filter(['apple', 'apricot', 'banana'], fn (string $fruit) => str_starts_with($fruit, (string) ($request->body['prefix'] ?? '')))),
];
