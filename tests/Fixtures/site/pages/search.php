<?php

declare(strict_types=1);

use Lapis\Data\Columns\Text;
use Lapis\Routing\Get;
use Lapis\Routing\Post;
use Tempest\Http\Request;

use function Lapis\validate;

// A part htmx may ask for alone (data-lapis-fragment): FragmentTest, docs/page-functions.md.
$load = #[Get] fn () => ['found' => []];

$find = #[Post] function (Request $request) {
    $values = validate($request, ['term' => new Text('Term', required: true)]);

    return ['term' => $values['term'], 'found' => [strtoupper($values['term']), strrev($values['term'])]];
};
?>
<x-layout>
    <h1>Search</h1>
    <form method="post" hx-post hx-target="#results" hx-swap="outerHTML">
        <input name="term">
    </form>
    <ul id="results" data-lapis-fragment>
        <li :if="isset($errors['term'])" class="error">{{ $errors['term'] }}</li>
        <li :foreach="$found as $item">{{ $item }}</li>
    </ul>
    <p id="note">Not a fragment.</p>
</x-layout>
