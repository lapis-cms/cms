<?php

declare(strict_types=1);

use Lapis\Routing\Query;
use Tempest\Http\Request;

// A template that answers QUERY by rendering again with the results.
$find = #[Query] fn (Request $request) => ['found' => strtoupper((string) ($request->body['term'] ?? ''))];
?>
<x-layout>
    <h1>Finder</h1>
    <p class="found" :if="isset($found)">Found: {{ $found }}</p>
</x-layout>
