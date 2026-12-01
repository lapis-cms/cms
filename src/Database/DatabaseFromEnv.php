<?php

declare(strict_types=1);

namespace Lapis\Database;

use Lapis\Paths;
use RuntimeException;
use Tempest\Database\Config\DatabaseConfig;
use Tempest\Database\Config\DatabaseDialect;
use Tempest\Database\Config\MysqlConfig;
use Tempest\Database\Config\PostgresConfig;
use Tempest\Database\Config\SQLiteConfig;

use function Tempest\env;

/**
 * @internal The site's database: SQLite in storage/content by default, MySQL or
 * PostgreSQL with DB_CONNECTION=mysql or pgsql and DB_HOST, DB_PORT,
 * DB_DATABASE, DB_USERNAME, DB_PASSWORD in .env.
 */
final class DatabaseFromEnv
{
    /** @throws RuntimeException an unknown DB_CONNECTION */
    public static function config(Paths $paths): DatabaseConfig
    {
        $env = static fn (string $key, string $default = ''): string => (string) env($key, $default);

        $connection = $env('DB_CONNECTION', default: 'sqlite');

        return match ($connection) {
            'sqlite' => new SQLiteConfig(path: $paths->content('lapis.sqlite')),
            'mysql' => new MysqlConfig(
                host: $env('DB_HOST', default: '127.0.0.1'),
                port: $env('DB_PORT', default: '3306'),
                username: $env('DB_USERNAME', default: 'root'),
                password: $env('DB_PASSWORD'),
                database: $env('DB_DATABASE', default: 'lapis'),
                parameters: ['charset' => 'utf8mb4'],
            ),
            'pgsql' => new PostgresConfig(
                host: $env('DB_HOST', default: '127.0.0.1'),
                port: $env('DB_PORT', default: '5432'),
                username: $env('DB_USERNAME', default: 'postgres'),
                password: $env('DB_PASSWORD'),
                database: $env('DB_DATABASE', default: 'lapis'),
            ),
            default => throw new RuntimeException("DB_CONNECTION must be sqlite, mysql or pgsql, not {$env('DB_CONNECTION')}."),
        };
    }

    /** What a connection needs before Lapis's SQL runs on it. */
    public static function prepare(Db $db): void
    {
        if (DatabaseDialect::MYSQL !== $db->dialect()) {
            return;
        }

        // MySQL: "double quotes" are identifiers, as in SQLite and PostgreSQL (Lapis's SQL quotes so).
        $db->run("SET SESSION sql_mode = CONCAT(@@SESSION.sql_mode, ',ANSI_QUOTES')");
    }
}
