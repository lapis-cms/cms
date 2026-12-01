<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations\Statements;

use Override;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\QueryStatement;

/**
 * @internal A statement only SQLite has (a PRAGMA): nothing on other databases
 * (Tempest skips an empty statement).
 */
final readonly class SqliteOnly implements QueryStatement
{
    /** The statement as SQLite takes it. */
    public function __construct(
        private string $statement,
    ) {}

    /** The statement on SQLite, nothing elsewhere. */
    #[Override]
    public function compile(DatabaseDialect $dialect): string
    {
        return DatabaseDialect::SQLITE === $dialect ? $this->statement : '';
    }
}
