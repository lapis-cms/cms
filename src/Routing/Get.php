<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers GET requests. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Get extends Method
{
    /** Answers GET (and HEAD). */
    public function __construct()
    {
        parent::__construct('GET');
    }
}
