<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers PATCH requests. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Patch extends Method
{
    /** Answers PATCH. */
    public function __construct()
    {
        parent::__construct('PATCH');
    }
}
