<?php

declare(strict_types=1);

namespace Lapis\Database\Migrations\Statements;

use Override;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\QueryStatement;

use function sprintf;
use function str_replace;

/**
 * @internal A TEXT column with a default on every database. Tempest's
 * TextStatement leaves the default out on MySQL, which takes none as a
 * literal for TEXT: there it is an expression, DEFAULT (''), MySQL 8.0.13 and
 * later. Without it, an insert that leaves the column out fails in MySQL's
 * strict mode.
 */
final readonly class TextWithDefault implements QueryStatement
{
    /** The column, its default and whether it may hold NULL. */
    public function __construct(
        private string $name,
        private string $default,
        private bool $nullable = false,
    ) {}

    /** The column's definition: DEFAULT 'x', or DEFAULT ('x') on MySQL. */
    #[Override]
    public function compile(DatabaseDialect $dialect): string
    {
        $literal = "'" . str_replace("'", replace: "''", subject: $this->default) . "'";

        return sprintf(
            '%s TEXT %s %s',
            $dialect->quoteIdentifier($this->name),
            DatabaseDialect::MYSQL === $dialect ? "DEFAULT ({$literal})" : "DEFAULT {$literal}",
            $this->nullable ? '' : 'NOT NULL',
        );
    }
}
