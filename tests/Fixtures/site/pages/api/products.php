<?php

declare(strict_types=1);


// GET /api/products: JSON (a route file: no template).
return fn ($cms) => ['items' => array_map(
    static fn (array $p) => ['name' => $p['name'], 'price' => $p['price']],
    $cms->data('products')->where('available', true)->orderBy('price')->get(),
)];
