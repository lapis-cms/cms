<?php

declare(strict_types=1);

$items = [['title' => 'First item'], ['title' => 'Second item']];
?>
<x-layout>
    <ul>
        <li :foreach="$items as $n => $item">
            <x-block :name="'item_' . $n . '_title'" tag="h3" :default="$item['title']" />
        </li>
    </ul>
</x-layout>
