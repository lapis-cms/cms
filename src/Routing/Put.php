<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers PUT requests. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Put extends Method
{
    /** Answers PUT. */
    public function __construct()
    {
        parent::__construct('PUT');
    }
}
