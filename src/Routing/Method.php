<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Attribute;

use function array_map;
use function array_values;

/**
 * HTTP methods a function in a page file answers:
 *
 *   $send = #[Method('POST', 'PUT')] function (Request $request) { … };
 *
 * Shorthands: #[Get], #[Post], #[Put], #[Patch], #[Delete], #[Query].
 */
#[Attribute(Attribute::TARGET_FUNCTION | Attribute::IS_REPEATABLE)]
class Method
{
    /** @var list<string> */
    public readonly array $methods;

    /** The HTTP methods the function answers, e.g. #[Method('GET', 'POST')]. */
    public function __construct(string ...$methods)
    {
        $this->methods = array_values(array_map('strtoupper', $methods));
    }
}
