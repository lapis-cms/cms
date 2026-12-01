<?php

declare(strict_types=1);

[$root, $kernelRoot, $storage] = require dirname(__DIR__) . '/boot.php';

Lapis\Lapis::web($root, $kernelRoot, $storage)->run();
