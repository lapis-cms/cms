<?php

declare(strict_types=1);

require_once __DIR__ . '/bootstrap.php';

use Lapis\Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');
