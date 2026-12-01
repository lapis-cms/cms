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
 * @internal Lapis schema step 6: Redirects (automatic on path change, and manual) and the 404 log.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class Redirects implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '06_redirects';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('redirects', [
                new VarcharStatement('from_path', nullable: true),
                new TextStatement('to_url'),
                new IntegerStatement('status', default: 301),
                new IntegerStatement('auto', default: 0),
                new IntegerStatement('hits', default: 0),
                new TextStatement('last_hit_at', nullable: true),
                new TextStatement('created_at'),
                new PrimaryKeyOn('from_path'),
            ]),
            new CreateTableStatement('not_found', [
                new VarcharStatement('path', nullable: true),
                new IntegerStatement('hits', default: 1),
                new TextStatement('referrer', nullable: true),
                new TextStatement('first_at'),
                new TextStatement('last_at'),
                new PrimaryKeyOn('path'),
            ]),
        );
    }
}
