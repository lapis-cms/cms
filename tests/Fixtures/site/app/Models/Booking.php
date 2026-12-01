<?php

declare(strict_types=1);

namespace App\Models;

use Tempest\Database\IsDatabaseModel;
use Tempest\Database\PrimaryKey;
use Tempest\Database\Table;

/** A Tempest model in the site's app/ folder (the "A" way of custom data). */
#[Table('bookings')]
final class Booking
{
    use IsDatabaseModel;

    /** The row's id. */
    public PrimaryKey $id;

    /** A booking: who, on which day, and for how many people. */
    public function __construct(
        public string $name = '',
        public string $day = '',
        public int $people = 1,
    ) {}
}
