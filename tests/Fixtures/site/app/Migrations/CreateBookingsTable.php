<?php

declare(strict_types=1);

namespace App\Migrations;

use Tempest\Database\MigratesDown;
use Tempest\Database\MigratesUp;
use Tempest\Database\QueryStatement;
use Tempest\Database\QueryStatements\CreateTableStatement;
use Tempest\Database\QueryStatements\DropTableStatement;

final class CreateBookingsTable implements MigratesUp, MigratesDown
{
    /** Tempest's name for it. */
    public string $name = '2026-11-24_create_bookings_table';

    /** Creates the bookings table. */
    public function up(): QueryStatement
    {
        return new CreateTableStatement('bookings')
            ->primary()
            ->text('name')
            ->text('day')
            ->integer('people', default: 1);
    }

    /** Drops it. */
    public function down(): QueryStatement
    {
        return new DropTableStatement('bookings');
    }
}
