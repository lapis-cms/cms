<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\IntegerStatement;

/**
 * @internal Lapis schema step 14: A page can unpublish itself at a unix time (pages.unpublish_at).
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 */
final class PageExpiration implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '14_page_expiration';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new AlterTableStatement('pages')->add(new IntegerStatement('unpublish_at', nullable: true)),
        );
    }
}
