<?php
// No Section returned: labelled "Quotes"; the setup block's variables reach the template, as a page file's do.
$quotes = [['quote' => 'Lovely place!'], ['quote' => 'Would come again.']];
?>
<section class="quotes">
    <x-repeat name="quotes" tag="ul" item-tag="li" :items="$quotes">
        <x-block name="quote" tag="blockquote">A kind word</x-block>
    </x-repeat>
</section>
