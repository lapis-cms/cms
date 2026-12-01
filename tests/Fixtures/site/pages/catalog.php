<?php

declare(strict_types=1);

use Lapis\Routing\Get;

// The pagination example of docs/data.md (DataTest).
$load = #[Get] fn ($cms) => ['products' => $cms->data('products')->search($cms->query('q'))->paginate(page: (int) $cms->query('page', 1), perPage: 2)];
?>
<article :foreach="$products->data as $product">{{ $product['name'] }}</article>
<nav>
    <a :foreach="$products->pageRange as $n" :href="'?page=' . $n" :aria-current="$n === $products->currentPage ? 'page' : null">{{ $n }}</a>
</nav>
