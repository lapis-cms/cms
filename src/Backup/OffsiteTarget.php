<?php

declare(strict_types=1);

namespace Lapis\Backup;

use RuntimeException;

/**
 * Where backups are copied off the server (LapisConfig backupOffsite:).
 * Lapis has S3Target (AWS S3, Cloudflare R2, MinIO, Backblaze B2, …) and
 * SftpTarget; a site may write its own.
 *
 * @api
 */
interface OffsiteTarget
{
    /**
     * Where the backups go, for messages: s3://bucket/prefix. No secrets.
     *
     * @mutation-free
     */
    public function name(): string;

    /**
     * Copies a local file there as $name (letters, digits, '.', '-' and '_').
     *
     * @throws RuntimeException
     */
    public function upload(string $file, string $name): void;

    /**
     * The names of the files there.
     *
     * @return list<string>
     *
     * @throws RuntimeException
     */
    public function list(): array;

    /** @throws RuntimeException */
    public function delete(string $name): void;
}
