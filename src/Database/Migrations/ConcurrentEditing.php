<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\PrimaryKeyOn;
use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IndexStatement;
use Tempest\Database\QueryStatements\IntegerStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 14: Concurrent editing. A block's version counts its draft
 * saves (a stale save is refused with 409); editor_presence holds who has which page open
 * (one row per browser tab, refreshed by a heartbeat, seen_at in unix seconds).
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 */
final class ConcurrentEditing implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '14_concurrent_editing';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new AlterTableStatement('blocks')->add(new IntegerStatement('version', default: 0)),
            new CreateTableStatement('editor_presence', [
                new IntegerStatement('user_id'),
                new VarcharStatement('tab_id', size: 64),
                new VarcharStatement('path'),
                new VarcharStatement('locale', size: 16, default: ''),
                new IntegerStatement('seen_at'),
                new PrimaryKeyOn('user_id', 'tab_id'),
            ]),
            new IndexStatement('editor_presence', ['path', 'locale']),
        );
    }
}
