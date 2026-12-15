<?php

declare(strict_types=1);

namespace Lapis\Events;

/**
 * A backup was written to storage/backups (`./lapis backup`, `backup:daily`).
 * A listener copies it somewhere else, or reports it.
 */
final readonly class BackupCreated
{
    /** The file's full path, its name (lapis-20261215-030000.tar.gz), its size in bytes and when it was made (Unix seconds). */
    public function __construct(
        public string $path,
        public string $name,
        public int $size,
        public int $createdAt,
    ) {}
}
