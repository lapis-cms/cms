<?php
/**
 * Pagination links for PaginatedData: <x-pagination :pages="$items" />.
 * Attributes: param (default "page"), preserve (default true), label, previous, next, class, hx-*.
 * See Lapis\View\PaginationRenderer.
 */

$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }

$__pages = $__attributes['pages'] ?? null;
?><?php if ($__pages instanceof \Tempest\Support\Paginator\PaginatedData): ?>{!! \Tempest\Container\get(\Lapis\View\PaginationRenderer::class)->render($__pages, $__attributes) !!}<?php endif; ?>