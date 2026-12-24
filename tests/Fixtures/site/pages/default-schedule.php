<?php $events = [['event' => 'Tasting', 'at' => '17:30', 'live' => true], ['event' => 'Closing', 'at' => '22:00']]; ?>
<x-layout>
    <h1>Programme</h1>
    <x-block type="schedule" name="events" :default="$events">No schedule yet.</x-block>
</x-layout>
