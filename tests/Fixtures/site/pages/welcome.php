<?php

declare(strict_types=1);

use Lapis\Middleware\RateLimit;
use Lapis\Routing\Get;
use Lapis\Routing\Middleware;
use Lapis\Routing\Post;
use Tempest\Http\Request;
use Tempest\Http\Responses\Redirect;

// Loader: the page's data.
$load = #[Get] fn (Request $request) => ['greeting' => 'Hello, ' . ($request->query['name'] ?? 'guest') . '!'];

// The form on the same page.
$send = #[Post, Middleware(new RateLimit(3, 60))] function (Request $request) {
    $name = trim((string) ($request->body['name'] ?? ''));

    if ('' === $name) {
        return ['error' => 'Enter your name.'];
    }

    return new Redirect('/welcome?name=' . rawurlencode($name));
};
?>
<x-layout>
    <h1 class="greeting">{{ $greeting }}</h1>
    <p class="error" :if="isset($error)">{{ $error }}</p>
    <form method="post"><input name="name"><button>Send</button></form>
</x-layout>
