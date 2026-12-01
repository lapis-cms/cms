<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\SiteCodeWasInvalid;

use function in_array;

/**
 * `./lapis doctor` is collecting its checks. A plugin adds its own lines:
 * $event->check('warn', 'Tailwind', 'not built – ./lapis tailwind:build').
 * 'fail' makes doctor (and deploy) exit with an error; 'warn' and 'info'
 * are shown only.
 */
final class DoctorChecking
{
    /** @var list<array{0: 'ok'|'warn'|'fail'|'info', 1: string, 2: string}> */
    public private(set) array $checks = [];

    /** @param bool $production whether ENVIRONMENT is production */
    public function __construct(
        public readonly bool $production,
    ) {}

    /**
     * Adds a line to the report.
     *
     * @param 'ok'|'warn'|'fail'|'info' $status any other is a bug in the plugin (SiteCodeWasInvalid)
     */
    public function check(string $status, string $label, string $detail): void
    {
        if (! in_array($status, ['ok', 'warn', 'fail', 'info'], strict: true)) {
            throw new SiteCodeWasInvalid("Unknown doctor status '{$status}': ok, warn, fail or info.");
        }

        $this->checks[] = [$status, $label, $detail];
    }
}
