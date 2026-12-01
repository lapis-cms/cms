<?php

declare(strict_types=1);


use Lapis\Middleware\BasicAuth;
use Lapis\Middleware\NoIndex;
use Lapis\Middleware\Skip;

return [
    new BasicAuth('client', 'secret', allowEditors: false),
    NoIndex::class,

    // The rest of the client area needs the password, this page does not.
    'public' => new Skip(BasicAuth::class),
];
