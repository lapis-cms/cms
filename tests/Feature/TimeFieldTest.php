<?php

declare(strict_types=1);

use Lapis\Settings\Fields\Rows;
use Lapis\Settings\Fields\Text;
use Lapis\Settings\Fields\Time;

it('keeps a time of day as HH:MM, anything else becomes the default', function () {
    $time = new Time('Opens', default: '09:00');

    expect($time->normalize('7:05'))
        ->toBe('07:05')
        ->and($time->normalize(' 23:59 '))
        ->toBe('23:59')
        ->and($time->normalize('24:00'))
        ->toBe('09:00')
        ->and($time->normalize('7:5'))
        ->toBe('09:00')
        ->and($time->normalize('noon'))
        ->toBe('09:00')
        ->and($time->normalize(['08:00']))
        ->toBe('09:00')
        ->and(new Time('Closes')->normalize(''))
        ->toBeNull()
        ->and($time->jsonSerialize()['type'])
        ->toBe('time');
});

it('cleans each sub field of rows by its own type', function () {
    $rows = new Rows('Hours', fields: ['days' => new Text('Days'), 'open' => new Time('Opens')]);

    expect($rows->normalize([['days' => ' Mon ', 'open' => '8:00'], ['days' => 'Tue', 'open' => 'later'], 'junk']))
        ->toBe([['days' => 'Mon', 'open' => '08:00'], ['days' => 'Tue', 'open' => null]]);
});
