<?php

declare(strict_types=1);

namespace Lapis\Events;

/**
 * `./lapis assets:compile` (and so `./lapis deploy`) is about to write
 * public/assets. A plugin builds files into assets/ here first, e.g. CSS from
 * a compiler. A handler that cannot build calls fail(): nothing is compiled
 * and the command exits with an error, so stale assets are not deployed.
 */
final class AssetsCompiling
{
    /** @var list<string> */
    public private(set) array $failures = [];

    /** Stops the compile with this message (e.g. a build that failed). */
    public function fail(string $message): void
    {
        $this->failures[] = $message;
    }
}
