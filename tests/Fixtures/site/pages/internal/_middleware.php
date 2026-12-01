<?php

declare(strict_types=1);


use Lapis\Middleware\Headers;
use Lapis\Middleware\RequireEditor;

return [
    new RequireEditor(),
    new Headers(['Content-Security-Policy' => "default-src 'self'"]),
];
