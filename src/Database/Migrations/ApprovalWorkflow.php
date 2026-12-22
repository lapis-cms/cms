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
 * @internal Lapis schema step 17: Editorial approval workflow (review requests).
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class ApprovalWorkflow implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '17_approval_workflow';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('review_requests', [
                new PrimaryKeyStatement(),
                new VarcharStatement('scope'),
                new IntegerStatement('page_id', nullable: true),
                new VarcharStatement('status'),
                new IntegerStatement('submitted_by'),
                new TextStatement('submitted_note', nullable: true),
                new IntegerStatement('reviewed_by', nullable: true),
                new TextStatement('review_note', nullable: true),
                new TextStatement('created_at'),
                new TextStatement('reviewed_at', nullable: true),
            ]),
            new IndexStatement('review_requests', ['scope']),
            new IndexStatement('review_requests', ['page_id']),
            new IndexStatement('review_requests', ['status']),
        );
    }
}
