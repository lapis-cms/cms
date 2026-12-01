<?php

declare(strict_types=1);

namespace Lapis\Support;

use function extract;

use const EXTR_SKIP;

/** @internal Runs a PHP file of the site or a plugin (data, forms, middleware, page and route files). */
final class SiteFile
{
    /**
     * What the file returns. It runs in a scope of its own: no $this and none
     * of the caller's variables, only $data (and $__file, its own path).
     *
     * @param array<string, mixed> $__data
     */
    public static function run(string $__file, array $__data = []): mixed
    {
        extract($__data, EXTR_SKIP);
        unset($__data);

        /** @var mixed */
        return require $__file;
    }
}
