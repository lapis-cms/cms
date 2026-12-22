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
use Tempest\Database\QueryStatements\UniqueStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 19: OAuth 2.1 dynamic clients, PKCE authorization
 * codes, and user-bound MCP access/refresh/personal tokens for remote AI clients.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 */
final class McpOAuth implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '19_mcp_oauth';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new CreateTableStatement('mcp_clients', [
                new PrimaryKeyStatement(),
                new VarcharStatement('client_id', 128),
                new VarcharStatement('client_name', 160),
                new TextStatement('redirect_uris'),
                new VarcharStatement('created_at', 32),
            ]),
            new UniqueStatement('mcp_clients', ['client_id']),
            new CreateTableStatement('mcp_auth_codes', [
                new PrimaryKeyStatement(),
                new VarcharStatement('code_hash', 64),
                new VarcharStatement('client_id', 128),
                new IntegerStatement('user_id'),
                new TextStatement('redirect_uri'),
                new VarcharStatement('code_challenge', 128),
                new VarcharStatement('scope', 64),
                new VarcharStatement('resource', 255, nullable: true),
                new IntegerStatement('expires_at'),
                new VarcharStatement('created_at', 32),
            ]),
            new UniqueStatement('mcp_auth_codes', ['code_hash']),
            new CreateTableStatement('mcp_tokens', [
                new PrimaryKeyStatement(),
                new IntegerStatement('user_id'),
                new VarcharStatement('client_id', 128, nullable: true),
                new VarcharStatement('client_name', 160),
                new VarcharStatement('access_hash', 64),
                new VarcharStatement('refresh_hash', 64, nullable: true),
                new VarcharStatement('scope', 64),
                new IntegerStatement('expires_at', nullable: true),
                new IntegerStatement('refresh_expires_at', nullable: true),
                new VarcharStatement('last_used_at', 32, nullable: true),
                new VarcharStatement('revoked_at', 32, nullable: true),
                new VarcharStatement('created_at', 32),
            ]),
            new UniqueStatement('mcp_tokens', ['access_hash']),
            new IndexStatement('mcp_tokens', ['user_id']),
            new IndexStatement('mcp_tokens', ['refresh_hash']),
        );
    }
}
