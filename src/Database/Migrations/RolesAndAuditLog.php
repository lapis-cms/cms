<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\TextWithDefault;
use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IndexStatement;
use Tempest\Database\QueryStatements\IntegerStatement;
use Tempest\Database\QueryStatements\PrimaryKeyStatement;
use Tempest\Database\QueryStatements\TextStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 11: Roles (existing users stay admins), disabled accounts, the audit log.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class RolesAndAuditLog implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '11_roles_and_audit_log';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new AlterTableStatement('users')->add(new TextWithDefault('role', default: 'admin')),
            new AlterTableStatement('users')->add(new TextStatement('disabled_at', nullable: true)),
            new CreateTableStatement('audit_log', [
                new PrimaryKeyStatement(),
                new IntegerStatement('user_id', nullable: true),
                new TextWithDefault('user_name', default: ''),
                new TextStatement('action'),
                new TextWithDefault('subject', default: ''),
                new TextStatement('url', nullable: true),
                new TextStatement('detail', nullable: true),
                new VarcharStatement('created_at'),
            ]),
            new IndexStatement('audit_log', ['created_at']),
            new IndexStatement('audit_log', ['user_id', 'created_at']),
        );
    }
}
