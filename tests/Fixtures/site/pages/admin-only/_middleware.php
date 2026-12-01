<?php

declare(strict_types=1);


use Lapis\Auth\Role;
use Lapis\Middleware\RequireRole;

return [new RequireRole(Role::Admin)];
