<?php

declare(strict_types=1);

use App\Models\Booking;
use Lapis\Data\Columns\Date;
use Lapis\Data\Columns\Integer;
use Lapis\Data\Columns\Text;
use Lapis\Routing\Get;
use Lapis\Routing\Post;
use Tempest\Http\Request;
use Tempest\Http\Responses\Redirect;

use function Lapis\validate;

// A Tempest model (app/Models) behind a page: no data/*.php, own migration.
$load = #[Get] fn () => ['bookings' => Booking::select()->orderBy('day')->all()];

$book = #[Post] function (Request $request) {
    $values = validate($request, [
        'name' => new Text('Name', required: true),
        'day' => new Date('Day', required: true),
        'people' => new Integer('People', default: 1),
    ]);

    Booking::create(...$values);

    return new Redirect('/bookings');
};
?>
<x-layout>
    <h1>Bookings</h1>
    <ul>
        <li :foreach="$bookings as $booking" class="booking">{{ $booking->day }}: {{ $booking->name }} ({{ $booking->people }} people)</li>
    </ul>
</x-layout>
