<?php

declare(strict_types=1);

namespace Lapis\Testing;

use RuntimeException;

use function preg_match;

/** @internal Only a test bootstrap can authorize a destructive server database reset. */
final class TestDatabase
{
    /** @throws RuntimeException when the configured database is not an explicit test target */
    public static function guard(string $name, mixed $confirmed, string $environment): void
    {
        // Keep identifiers portable and within PostgreSQL's 63-byte limit to avoid truncation.
        $valid = preg_match('/\A(?=.{1,63}\z)[a-z][a-z0-9_]*_test(?:ing)?\z/', $name);

        if ('testing' !== $environment || $confirmed !== $name || 1 !== $valid) {
            throw new RuntimeException(
                'Refusing to reset the database. Use ENVIRONMENT=testing and a disposable DB_DATABASE ending in _test or _testing. Confirm its exact name with the LAPIS_TEST_DATABASE constant in phpunit.xml.',
            );
        }
    }
}
