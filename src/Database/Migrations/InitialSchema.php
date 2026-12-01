<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\PrimaryKeyOn;
use Lapis\Database\Migrations\Statements\SqliteOnly;
use Lapis\Database\Migrations\Statements\TextWithDefault;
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
 * @internal Lapis schema step 1: Pages, blocks, revisions, settings, users, uploads.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class InitialSchema implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '01_initial_schema';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new SqliteOnly('PRAGMA journal_mode = WAL'),
            new CreateTableStatement('pages', [
                new PrimaryKeyStatement(),
                new VarcharStatement('path'),
                new VarcharStatement('type', default: 'page'),
                new TextWithDefault('title', default: ''),
                new TextWithDefault('description', default: ''),
                new VarcharStatement('status', default: 'draft'),
                new IntegerStatement('sort', default: 0),
                new TextWithDefault('meta', default: '{}'),
                new TextStatement('published_at', nullable: true),
                new TextStatement('created_at'),
                new TextStatement('updated_at'),
            ]),
            new UniqueStatement('pages', ['path']),
            new IndexStatement('pages', ['type', 'status']),
            new CreateTableStatement('blocks', [
                new VarcharStatement('scope'),
                new VarcharStatement('name'),
                new TextWithDefault('type', default: 'text'),
                new TextStatement('value', nullable: true),
                new TextStatement('draft', nullable: true),
                new IntegerStatement('has_draft', default: 0),
                new TextStatement('updated_at'),
                new IntegerStatement('updated_by', nullable: true),
                new PrimaryKeyOn('scope', 'name'),
            ]),
            new CreateTableStatement('revisions', [
                new PrimaryKeyStatement(),
                new VarcharStatement('scope'),
                new VarcharStatement('name'),
                new TextStatement('value', nullable: true),
                new TextStatement('created_at'),
                new IntegerStatement('created_by', nullable: true),
            ]),
            new IndexStatement('revisions', ['scope', 'name', 'id']),
            new CreateTableStatement('settings', [
                new VarcharStatement('key', nullable: true),
                new TextStatement('value', nullable: true),
                new TextStatement('updated_at'),
                new PrimaryKeyOn('key'),
            ]),
            new CreateTableStatement('users', [
                new PrimaryKeyStatement(),
                new VarcharStatement('email'),
                new TextWithDefault('name', default: ''),
                new TextStatement('password'),
                new TextStatement('created_at'),
                new TextStatement('last_login_at', nullable: true),
            ]),
            new UniqueStatement('users', ['email']),
            new CreateTableStatement('uploads', [
                new PrimaryKeyStatement(),
                new VarcharStatement('path'),
                new TextStatement('original_name'),
                new TextStatement('mime'),
                new IntegerStatement('size'),
                new IntegerStatement('width', nullable: true),
                new IntegerStatement('height', nullable: true),
                new TextStatement('created_at'),
            ]),
            new UniqueStatement('uploads', ['path']),
        );
    }
}
