<?php

// GET /opening-hours/closed.json: the upcoming closed days (a route file from the plugin).
return fn ($cms) => ['items' => array_map(
    static fn (array $day) => ['day' => $day['day'], 'reason' => $day['reason']],
    $cms->data('closed-days')->where('day', '>=', date('Y-m-d'))->orderBy('day')->get(),
)];
