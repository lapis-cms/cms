<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations;

use Lapis\Database\Migrations\Statements\TextWithDefault;
use Override;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\AlterTableStatement;
use Tempest\Database\QueryStatements\CompoundStatement;
use Tempest\Database\QueryStatements\FloatStatement;
use Tempest\Database\QueryStatements\TextStatement;

/**
 * @internal Lapis schema step 5: Media manager: alt text, caption and focus point stored with the file.
 * Released: never edit it (Tempest checks its hash); a change is a new step.
 * Built with Tempest's statements, so it compiles for SQLite, MySQL and
 * PostgreSQL. A text column that is a key or indexed is a VARCHAR(255) (MySQL
 * cannot index TEXT); on SQLite both are TEXT.
 */
final class MediaDetails implements MigratesUp
{
    /** Tempest's name for the step: the prefix sorts Lapis's first. */
    public string $name = LapisMigrations::PREFIX . '05_media_details';

    /** The step's statements, run one after the other. */
    #[Override]
    public function up(): QueryStatement
    {
        return new CompoundStatement(
            new AlterTableStatement('uploads')->add(new TextWithDefault('alt', default: '')),
            new AlterTableStatement('uploads')->add(new TextWithDefault('caption', default: '')),
            new AlterTableStatement('uploads')->add(new FloatStatement('focus_x', default: 0.5)),
            new AlterTableStatement('uploads')->add(new FloatStatement('focus_y', default: 0.5)),
            new AlterTableStatement('uploads')->add(new TextStatement('updated_at', nullable: true)),
        );
    }
}
