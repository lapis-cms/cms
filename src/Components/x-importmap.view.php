<?php
/**
 * Renders the import map, stylesheets and module preloads.
 *
 *   <x-importmap />                       entrypoint "app"
 *   <x-importmap entrypoint="admin" />
 *   <x-importmap :entrypoints="['app', 'gallery']" />
 */

use function Lapis\cms;

// Only real attributes: Tempest also exposes the page's variables here.
$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }
$__entrypoints = $__attributes['entrypoints'] ?? [$__attributes['entrypoint'] ?? 'app'];
$__nonce = is_string($__attributes['nonce'] ?? null) ? $__attributes['nonce'] : null;
?>{!! cms()->importmap($__entrypoints, $__nonce) !!}
