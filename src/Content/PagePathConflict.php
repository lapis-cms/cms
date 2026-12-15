<?php

declare(strict_types=1);

namespace Lapis\Content;

use InvalidArgumentException;

/**
 * Thrown when creating, moving, or restoring a page onto a path already occupied by an active page in that language.
 */
final class PagePathConflict extends InvalidArgumentException {}
