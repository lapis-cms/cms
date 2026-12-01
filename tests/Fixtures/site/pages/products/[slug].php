<?php

declare(strict_types=1);

use Lapis\Routing\Cached;
use Lapis\Routing\Get;
use Lapis\Routing\Paths;

// A page per product, from the data table: no page records needed.
$load = #[Get, Cached(tables: ['products'])] function ($cms, string $slug) {
    $product = $cms->data('products')->where('available', true)->findBy('slug', $slug);

    return null === $product ? null : [
        'product' => $product,
        'title' => $product['name'],
        'description' => mb_substr(trim(strip_tags($product['description'] ?? '')), 0, 150),
    ];
};

$paths = #[Paths] fn ($cms) => array_map(
    static fn (array $p) => ['slug' => $p['slug'], 'lastmod' => $p['updated_at']],
    $cms->data('products')->where('available', true)->get(),
);
?>
<x-layout>
    <h1 class="product">{{ $product['name'] }}</h1>
    <p class="price">{{ $product['price'] }} EUR</p>
    <x-block name="extra" tag="p">A shared note for every product.</x-block>
</x-layout>
