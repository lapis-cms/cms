<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IndexStatement;
use Tempest\Database\QueryStatements\IntegerStatement;
use Tempest\Database\QueryStatements\PrimaryKeyStatement;
use Tempest\Database\QueryStatements\TextStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 16: The webhook outbox (deliveries, their retries and their log).
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class Outbox implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '16_outbox';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('lapis_outbox', [
                new PrimaryKeyStatement(),
                new TextStatement('event'),
                new TextStatement('url'),
                new TextStatement('payload'),
                new TextStatement('secret', nullable: true),
                new VarcharStatement('status'),
                new IntegerStatement('attempts', default: 0),
                new IntegerStatement('max_attempts', default: 5),
                new VarcharStatement('next_attempt_at', nullable: true),
                new IntegerStatement('last_status', nullable: true),
                new TextStatement('last_error', nullable: true),
                new TextStatement('delivered_at', nullable: true),
                new TextStatement('created_at'),
            ]),
            new IndexStatement('lapis_outbox', ['status', 'next_attempt_at']),
        );
    }
}
