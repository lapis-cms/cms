<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations\Statements;

use Override;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\QueryStatement;

use function array_map;
use function array_values;
use function implode;

/**
 * @internal A table's primary key on columns that are not an auto-incrementing id
 * (a text key, two columns), quoted for the dialect: Tempest's CreateTableStatement
 * has primary() for an id only.
 */
final readonly class PrimaryKeyOn implements QueryStatement
{
    /** @var list<string> */
    private array $columns;

    /** The key's columns, in order. */
    public function __construct(string ...$columns)
    {
        $this->columns = array_values($columns);
    }

    /** "PRIMARY KEY (`scope`, `name`)" in the table's definition. */
    #[Override]
    public function compile(DatabaseDialect $dialect): string
    {
        return 'PRIMARY KEY (' . implode(', ', array_map($dialect->quoteIdentifier(...), $this->columns)) . ')';
    }
}
