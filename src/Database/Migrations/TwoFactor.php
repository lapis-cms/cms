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
 * @internal Lapis schema step 14: Second sign-in factors (TOTP now; a passkey is one more `type`) and their recovery codes.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class TwoFactor implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '14_two_factor';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            // One row per factor of a user. `secret` is encrypted (SIGNING_KEY); confirmed_at stays NULL until the first code was entered.
            new CreateTableStatement('user_factors', [
                new PrimaryKeyStatement(),
                new IntegerStatement('user_id'),
                new VarcharStatement('type', size: 32),
                new TextStatement('secret'),
                new VarcharStatement('confirmed_at', nullable: true),
                new IntegerStatement('last_used_step', nullable: true),
                new VarcharStatement('created_at'),
            ]),
            new IndexStatement('user_factors', ['user_id', 'type']),
            // Single-use codes for a lost device: only their keyed hash is kept.
            new CreateTableStatement('user_recovery_codes', [
                new PrimaryKeyStatement(),
                new IntegerStatement('user_id'),
                new VarcharStatement('code_hash', size: 64),
                new VarcharStatement('used_at', nullable: true),
            ]),
            new IndexStatement('user_recovery_codes', ['user_id']),
        );
    }
}
