<?php
/**
 * A form from forms/{name}.php: <x-form name="contact" class="contact-form" />
 * With content, the content is the form's fields and button: <x-form name="contact"><input name="email">…</x-form>
 * See Lapis\Forms\Form.
 */

$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }

$__name = (string) ($__attributes['name'] ?? '');
$__form = \Tempest\Container\get(\Lapis\Forms\FormRegistry::class)->get($__name);

// After a submission without JavaScript: errors, old input or the success message.
$__state = $__form !== null ? (\Tempest\Container\get(\Tempest\Http\Session\Session::class)->consume('lapis.form.' . $__name) ?? []) : [];
$__markup = '';
if ($__form !== null && trim($slots['default']->content ?? '') !== '') { ob_start(); try { ?><x-slot /><?php $__markup = trim((string) ob_get_clean()); } catch (\Throwable $__e) { ob_end_clean(); throw $__e; } }
?><?php if ($__form === null): ?><!-- x-form: forms/{{ $__name }}.php not found --><?php else: ?>{!! \Tempest\Container\get(\Lapis\Forms\FormRenderer::class)->render($__form, $__attributes, $__state, $__markup) !!}<?php endif; ?>
