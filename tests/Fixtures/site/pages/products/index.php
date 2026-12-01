<?php

declare(strict_types=1);

$products = $cms->data('products')->where('available', true)->orderBy('price')->get();
?>
<x-layout>
    <h1>Products</h1>
    <ul class="products">
        <li :foreach="$products as $product"><strong>{{ $product['name'] }}</strong> <span>{{ $product['price'] }} EUR</span></li>
    </ul>
</x-layout>
