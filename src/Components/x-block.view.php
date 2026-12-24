<?php
/**
 * Editable content block. See Lapis\View\BlockView for usage.
 *
 * Default content comes from the slot, or from `:default="…"` (plain text,
 * evaluated at the call site – use it inside :foreach loops).
 *
 */

use function Lapis\cms;

// Only real attributes: Tempest also exposes the page's variables, and a $type
// or $global there must not change the block.
$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }
$__global = array_key_exists('global', $__attributes) && false !== $__attributes['global'];
$__block = cms()->blockView((string) ($__attributes['name'] ?? ''), (string) ($__attributes['type'] ?? 'text'), $__global, $__attributes);
?>{!! $__block->open() !!}<?php if ($__block->showDefault() && $__block->defaultText() !== null): echo $__block->tidyDefault(htmlspecialchars($__block->defaultText(), ENT_QUOTES)); elseif ($__block->showDefault() && ($__static = $__block->staticDefault($slots['default']->content ?? '')) !== null): echo $__block->tidyDefault($__static); elseif ($__block->showDefault()): ob_start(); try { ?><x-slot /><?php echo $__block->tidyDefault((string) ob_get_clean()); } catch (\Throwable $__e) { ob_end_clean(); throw $__e; } else: ?>{!! $__block->html() !!}<?php endif; ?>{!! $__block->close() !!}