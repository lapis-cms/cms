<?php

declare(strict_types=1);


use Lapis\Middleware\Cors;

return [new Cors(origins: ['*'])];
