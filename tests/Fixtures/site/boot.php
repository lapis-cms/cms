<?php

declare(strict_types=1);

/*
 * The package's own test site. Everything comes from the package:
 * vendor/ and .env of packages/cms, storage in this folder (git-ignored).
 * Returns the arguments for Lapis::web() / Lapis::console().
 */

$package = dirname(__DIR__, 3);

require "{$package}/vendor/autoload.php";

if (! is_file("{$package}/.env")) {
    Lapis\Support\Files::writePrivate("{$package}/.env", "ENVIRONMENT=local\nSIGNING_KEY=" . base64_encode(random_bytes(32)) . "\n");
}

return [__DIR__, $package, getenv('LAPIS_STORAGE') ?: null];
