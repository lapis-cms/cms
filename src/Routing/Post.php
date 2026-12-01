<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers POST requests. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Post extends Method
{
    /** Answers POST. */
    public function __construct()
    {
        parent::__construct('POST');
    }
}
