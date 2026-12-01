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
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 2: Login throttling by IP (survives new sessions).
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class LoginAttempts implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '02_login_attempts';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('login_attempts', [
                new VarcharStatement('ip'),
                new VarcharStatement('email'),
                new IntegerStatement('at'),
            ]),
            new IndexStatement('login_attempts', ['ip', 'at']),
        );
    }
}
