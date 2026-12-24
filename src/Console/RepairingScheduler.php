<?php

declare(strict_types=1);

namespace Lapis\Console;

use DateTime;
use Override;
use Tempest\Console\Scheduler;
use Tempest\Console\Scheduler\GenericScheduler;
use Tempest\Container\Decorates;

use function file_get_contents;
use function is_array;
use function is_file;
use function Tempest\Support\box;
use function unlink;
use function unserialize;

/**
 * @internal Tempest's scheduler writes down when each task last ran, and stops with an error
 * on every later run when that file was cut short (a full disk, a killed process). Without
 * the file it starts afresh, so a damaged one is removed first: due tasks run once more.
 */
#[Decorates(Scheduler::class)]
final readonly class RepairingScheduler implements Scheduler
{
    /** The scheduler of Tempest. */
    public function __construct(
        private Scheduler $scheduler,
    ) {}

    /** Runs the due tasks. */
    #[Override]
    public function run(?DateTime $date = null): void
    {
        $file = GenericScheduler::getCachePath();
        $damaged = is_file($file) && ! self::readable($file);

        if ($damaged) {
            unlink($file);
        }

        $this->scheduler->run($date);
    }

    /** Whether the file holds the array the scheduler expects. */
    private static function readable(string $file): bool
    {
        [$readable] = box(static fn (): bool => is_array(unserialize((string) file_get_contents($file), ['allowed_classes' => false])));

        return $readable;
    }
}
