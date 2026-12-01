<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Db;
use Tempest\Database\Migrations\MigrationManager;
use Tempest\Database\Migrations\RunnableMigrations;

use function hash;
use function implode;

/**
 * @internal Runs every migration on boot, all of them Tempest migrations:
 * Lapis's own (this folder), the plugins' and the site's (app/), in name
 * order, so Lapis's come first (0000-00-01_lapis_…). Only when the set of
 * migrations changed: its fingerprint is kept in lapis_meta.
 */
final readonly class LapisMigrations
{
    /** Lapis's migrations sort before any dated one (2026-…) and after Tempest's own table (0000-00-00). */
    public const string PREFIX = '0000-00-01_lapis_';

    /** The lapis_meta key of the fingerprint of the migrations' names. */
    private const string FINGERPRINT = 'migrations';

    /** The container gives Tempest's migration manager and the discovered migrations. */
    public function __construct(
        private MigrationManager $manager,
        private RunnableMigrations $migrations,
        private Db $db,
    ) {}

    /** Runs what has not run yet: on boot, and by ./lapis migrate:up. */
    public function migrate(): void
    {
        $fingerprint = hash('xxh128', implode('|', $this->names()));

        // The same migrations as on the last run: nothing to do (one query instead of Tempest's checks).
        $current = $this->tableExists('lapis_meta') && $this->db->value('SELECT value FROM lapis_meta WHERE "key" = ?', [self::FINGERPRINT]) === $fingerprint;

        if ($current) {
            return;
        }

        $this->manager->up();

        $this->db->upsert('lapis_meta', ['key' => self::FINGERPRINT, 'value' => $fingerprint], ['key'], ['value']);
    }

    /**
     * Every migration this installation has (Lapis's, the plugins', the site's).
     *
     * @return list<string>
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->migrations as $migration) {
            $names[] = $migration->name;
        }

        return $names;
    }

    /** Whether the table exists (a fresh database has none yet). */
    private function tableExists(string $name): bool
    {
        return $this->db->tableExists($name);
    }
}
