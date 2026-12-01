<?php

declare(strict_types=1);


use Lapis\Middleware\Cors;

return [
    new Cors(
        origins: ['https://app.example.com', 'https://*.partner.test'],
        methods: ['GET', 'POST'],
        expose: ['X-Total'],
        credentials: true,
    ),
];
