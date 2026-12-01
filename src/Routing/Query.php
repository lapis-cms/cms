<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

/** A function in a page file that answers QUERY requests: a safe, read-only request with a body (e.g. a search sent as JSON). Not cross-site checked and never page-cached. See Method. */
#[Attribute(Attribute::TARGET_FUNCTION)]
final class Query extends Method
{
    /** Answers QUERY (a read-only request with a body). */
    public function __construct()
    {
        parent::__construct('QUERY');
    }
}
