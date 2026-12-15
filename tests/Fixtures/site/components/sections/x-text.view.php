<?php
use Lapis\Sections\Section;

$section = new Section(label: 'Text', description: 'A heading and formatted text', category: 'Content');
?>
<section class="text">
    <x-block name="heading" tag="h2">A heading</x-block>
    <x-block name="body" type="richtext"><p>Some text.</p></x-block>
</section>
