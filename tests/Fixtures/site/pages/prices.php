<?php

declare(strict_types=1);

$prices = [
    ['title' => 'Single session', 'price' => '12 000 EUR', 'badge' => 'café'],
    ['title' => 'Pass (5 sessions)', 'price' => '55 000 EUR'],
];

// Closures go in the setup block: Tempest's parser reads the ">" of "=>" in an attribute as the end of the tag.
$priceAttributes = fn (array $data, int $i) => ['data-index' => $i, 'class' => isset($data['badge']) ? 'featured' : null];
?>
<x-layout>
    <h1>Prices</h1>
    <x-repeat name="prices" tag="ul" item-tag="li" item-class="price" :items="$prices" class="price-list" :item-attributes="$priceAttributes">
        <x-block name="title" tag="h3">New item</x-block>
        <x-block name="price" tag="p" class="amount">0 EUR</x-block>
        <?php if ($cms->item('badge')): ?><small class="badge">{{ $cms->item('badge') }}</small><?php endif; ?>
    </x-repeat>
</x-layout>
