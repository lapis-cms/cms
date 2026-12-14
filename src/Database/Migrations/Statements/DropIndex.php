<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations\Statements;

use Override;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\QueryStatement;

use function array_values;
use function implode;
use function Tempest\Support\str;

/**
 * @internal Drops an index made by Tempest's IndexStatement or UniqueStatement
 * (named <table>_<columns>, snake case). MySQL names the table, SQLite and
 * PostgreSQL do not.
 */
final readonly class DropIndex implements QueryStatement
{
    /** @var list<string> */
    private array $columns;

    /** The table and the columns the index was made on. */
    public function __construct(
        private string $table,
        string ...$columns,
    ) {
        $this->columns = array_values($columns);
    }

    /** "DROP INDEX `pages_path`" (MySQL: "… ON `pages`"). */
    #[Override]
    public function compile(DatabaseDialect $dialect): string
    {
        $name = $dialect->quoteIdentifier(str($this->table . '_' . implode('_', $this->columns))->snake()->toString());

        if (DatabaseDialect::MYSQL === $dialect) {
            return "DROP INDEX {$name} ON " . $dialect->quoteIdentifier($this->table);
        }

        return "DROP INDEX {$name}";
    }
}
