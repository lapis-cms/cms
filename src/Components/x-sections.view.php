<?php
/**
 * A page built from sections: editors add, reorder, duplicate and delete them on the page.
 *
 *   <x-sections name="body" :allow="['hero', 'text', 'cta']" :max="12" :default="['hero', 'text']" />
 *
 * Each section type is a template in components/sections/x-{type}.view.php (see Lapis\Sections\Section);
 * its <x-block>s belong to the section ("body.{id}.title"). Without :allow every type
 * is allowed. :default lists the sections of a page nobody has edited yet: 'hero' or
 * ['type' => 'hero', 'title' => 'Welcome'] (the data its blocks show, as a repeat item's).
 * See Lapis\View\SectionsView.
 */

use function Lapis\cms;

// Only real attributes: Tempest also exposes the page's variables.
$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }
$__global = array_key_exists('global', $__attributes) && false !== $__attributes['global'];
?>{!! cms()->sections((string) ($__attributes['name'] ?? ''), $__global, $__attributes) !!}
