<?php

declare(strict_types=1);

// The package is tested on its own: `composer install` in this folder.
$autoload = __DIR__ . '/../vendor/autoload.php';

if (! is_file($autoload)) {
    fwrite(STDERR, data: "Run composer install in the package folder first.\n");
    exit(1);
}

$loader = require $autoload;
$loader->addPsr4('Lapis\\Tests\\', __DIR__);
