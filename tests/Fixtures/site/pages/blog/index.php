<?php

declare(strict_types=1);

$posts = $cms->pages(under: 'blog', type: 'post', limit: 2, offset: (int) $cms->query('offset', 0));
?>
<?php if ($cms->htmx('posts')): ?>
<li :foreach="$posts as $post">{{ $post->title }}</li>
<?php else: ?>
<x-layout>
    <h1>Blog</h1>
    <ul id="posts"><li :foreach="$posts as $post">{{ $post->title }}</li></ul>
</x-layout>
<?php endif; ?>
