<?php

declare(strict_types=1);

namespace Lapis\View;

use Lapis\Support\Files;
use RuntimeException;

use function bin2hex;
use function file_get_contents;
use function filemtime;
use function is_dir;
use function is_file;
use function random_bytes;
use function time;
use function touch;

use const GLOB_ONLYDIR;

/**
 * @internal The folder of Tempest's compiled views. A compiled page includes its compiled
 * components by their path, so deleting them under a request that is being served would make
 * it fail. Clearing starts a new folder instead (its name is in the file "current"), and
 * the old one stays for a minute for the requests that began with it.
 */
final readonly class CompiledViews
{
    /** How long a replaced folder stays, in seconds. */
    private const int KEEP = 60;

    /** The folder that holds the compiled views' folders. */
    public function __construct(
        private string $root,
    ) {}

    /** Where this request reads and writes compiled views. */
    public function directory(): string
    {
        $current = "{$this->root}/current";
        $exists = is_file($current);

        return $this->root . '/' . ($exists ? (string) file_get_contents($current) : 'first');
    }

    /**
     * New requests compile every view again. Folders replaced more than a minute ago are deleted.
     *
     * @throws RuntimeException if the new folder's name cannot be written
     */
    public function clear(): void
    {
        $replaced = $this->directory();
        $used = is_dir($replaced);

        if ($used) {
            touch($replaced); // its minute starts now
        }

        $written = Files::writeAtomic("{$this->root}/current", bin2hex(random_bytes(8)));

        if (! $written) {
            throw new RuntimeException("Cannot write to {$this->root}: the compiled views are not cleared.");
        }

        $current = $this->directory();

        foreach (Files::glob("{$this->root}/*", GLOB_ONLYDIR) as $directory) {
            $expired = (int) filemtime($directory) < (time() - self::KEEP);

            if ($expired && $directory !== $current) {
                Files::deleteDirectory($directory);
            }
        }
    }
}
