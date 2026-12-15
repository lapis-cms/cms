<?php

declare(strict_types=1);

$greeting = 'Hello from the setup block';
?>
<x-layout>
    <x-block name="title" tag="h1">Home title</x-block>
    <x-block name="lead" tag="p" class="lead" help="One short sentence, no <b>bold</b> & no fuss">An intro sentence on the home page.</x-block>
    <p class="greeting">{{ $greeting }}</p>
    <x-block name="intro" tag="p" class="intro" multiline>A second editable paragraph.</x-block>
    <x-block name="portrait" type="image" :src="$cms->asset('images/portrait.svg')" alt="Portrait" width="240" height="300" style="object-fit:cover" />
    <x-block name="cta" type="link" class="button" href="/contact">Write to us</x-block>
    <x-block name="body" type="richtext"><p>Default text</p></x-block>
</x-layout>
