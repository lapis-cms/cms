<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers DELETE requests. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Delete extends Method
{
    /** Answers DELETE. */
    public function __construct()
    {
        parent::__construct('DELETE');
    }
}
