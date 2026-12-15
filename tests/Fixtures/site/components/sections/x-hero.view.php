<?php
use Lapis\Sections\Section;

$section = new Section(
    label: 'Hero',
    description: 'A big headline with a button',
    category: 'Intro',
    icon: '★',
);
?>
<section class="hero">
    <x-block name="title" tag="h1">A headline that says it all</x-block>
    <x-block name="cta" type="link" class="button" href="/contact">Get in touch</x-block>
</section>
