<?php

declare(strict_types=1);

namespace Lapis;

use RuntimeException;

/**
 * The site's or a plugin's code is wrong: a data or form file returns
 * something else, a _middleware.php lists no middleware, a page function
 * asks for a parameter nothing fills, two plugins register the same name.
 * A bug to fix there, not a case for callers (an unchecked exception in mago.toml).
 */
final class SiteCodeWasInvalid extends RuntimeException {}
