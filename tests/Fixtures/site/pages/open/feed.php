<?php

declare(strict_types=1);

use Lapis\Routing\Get;
use Lapis\Routing\Post;

// Public and read-only for other origins; the POST is not opened up by `*`.
return [
    #[Get] fn () => ['items' => ['news']],
    #[Post] fn () => ['ok' => true],
];
