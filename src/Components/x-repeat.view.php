<?php
/**
 * A list the editor can extend: add, remove, reorder, duplicate items.
 *
 *   <x-repeat name="prices" tag="ul" item-tag="li" :items="[['title' => 'Single session', 'price' => '$40']]">
 *       <x-block name="title" tag="h3">New item</x-block>
 *       <x-block name="price" tag="p">$0</x-block>
 *   </x-repeat>
 *
 * Inside, <x-block> names are per item; their default comes from the item's
 * data (same key), else from their own slot. Other item data: $cms->item('key').
 * Per-item attributes: :item-attributes="$attrs" with, in the page's setup block,
 * $attrs = fn (array $data, int $index) => [...]; (not inline: Tempest's parser
 * reads the ">" of "=>" in an attribute as the end of the tag).
 * See Lapis\View\RepeatView.
 *
 * Each item is trimmed: Tempest puts line breaks around the slot, which would show as a space next to an icon.
 *
 * `:apply="[]"` on the template: class/style/id are placed by RepeatView::open(),
 * Tempest must not copy them onto the first element as well.
 */

use Lapis\View\RepeatView;

use function Lapis\cms;

$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }
$__global = array_key_exists('global', $__attributes) && false !== $__attributes['global'];
$__repeat = cms()->repeatView((string) ($__attributes['name'] ?? ''), $__global, $__attributes);
?>{!! $__repeat->open() !!}<?php foreach ($__repeat->ids as $__index => $__id): cms()->enterItem($__repeat, $__id); try { ?>{!! $__repeat->itemOpen($__id, $__index) !!}<?php ob_start(); try { ?><x-slot /><?php $__item = trim((string) ob_get_clean()); } catch (\Throwable $__e) { ob_end_clean(); throw $__e; } ?>{!! $__item !!}{!! $__repeat->itemClose() !!}<?php } finally { cms()->leaveItem(); } endforeach; ?><?php if ($__repeat->editing): cms()->enterItem($__repeat, RepeatView::TEMPLATE_ID); try { ?><template data-lapis-repeat-template :apply="[]">{!! $__repeat->itemOpen(RepeatView::TEMPLATE_ID, count($__repeat->ids)) !!}<?php ob_start(); try { ?><x-slot /><?php $__item = trim((string) ob_get_clean()); } catch (\Throwable $__e) { ob_end_clean(); throw $__e; } ?>{!! $__item !!}{!! $__repeat->itemClose() !!}</template><?php } finally { cms()->leaveItem(); } endif; ?>{!! $__repeat->close() !!}
