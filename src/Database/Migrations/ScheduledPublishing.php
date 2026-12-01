<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\PrimaryKeyOn;
use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IntegerStatement;
use Tempest\Database\QueryStatements\TextStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 7: Scheduled publishing of a page's drafts.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class ScheduledPublishing implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '07_scheduled_publishing';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('schedules', [
                new VarcharStatement('scope', nullable: true),
                new IntegerStatement('publish_at'),
                new IntegerStatement('created_by', nullable: true),
                new TextStatement('created_at'),
                new PrimaryKeyOn('scope'),
            ]),
        );
    }
}
