<?php
/**
 * /opening-hours: the plugin's own page. A site with its own
 * pages/opening-hours.php (in its layout) replaces it.
 *
 * Fully qualified \Tempest\Intl\translate(): a `use function` does not reach the slot of <x-block>.
 */
?><!doctype html>
<html :lang="$cms->locale()">
<meta charset="utf-8">
<title>{{ \Tempest\Intl\translate('opening_hours.title') }}</title>
<h1>{{ \Tempest\Intl\translate('opening_hours.title') }}</h1>
<x-block type="hours" name="opening_hours" global>{{ \Tempest\Intl\translate('opening_hours.coming_soon') }}</x-block>
