<?php
$intro = ['type' => 'hero', 'title' => 'Build anything'];
?>
<x-layout>
    <x-sections name="body" class="sections" item-class="section" :allow="['hero', 'text', 'quotes', 'gone']" :max="4" :default="[$intro, 'text']" />
    <x-block name="after" tag="p" class="after">After the sections</x-block>
</x-layout>
