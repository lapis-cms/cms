<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\DropIndex;
use Lapis\Database\Migrations\Statements\PrimaryKeyOn;
use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\IndexStatement;
use Tempest\Database\QueryStatements\TextStatement;
use Tempest\Database\QueryStatements\UniqueStatement;
use Tempest\Database\QueryStatements\VarcharStatement;

/**
 * @internal Lapis schema step 12: Pages get a language (locale, '' on a single-language site) and
 * a translation group; a path is unique per language; translated settings.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 */
final class Multilingual implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '12_multilingual';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new AlterTableStatement('pages')->add(new VarcharStatement('locale', size: 16, default: '')),
            new AlterTableStatement('pages')->add(new VarcharStatement('translation_group', size: 36, nullable: true)),
            new DropIndex('pages', 'path'),
            new UniqueStatement('pages', ['locale', 'path']),
            new IndexStatement('pages', ['translation_group']),
            new IndexStatement('pages', ['locale', 'type', 'status']),
            new CreateTableStatement('setting_translations', [
                new VarcharStatement('key'),
                new VarcharStatement('locale', size: 16),
                new TextStatement('value', nullable: true),
                new TextStatement('updated_at'),
                new PrimaryKeyOn('key', 'locale'),
            ]),
        );
    }
}
