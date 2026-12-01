<?php
/**
 * A form from forms/{name}.php: <x-form name="contact" class="contact-form" />
 * See Lapis\Forms\Form.
 */

$__attributes = [];
foreach ($attributes ?? [] as $__key => $__value) { $__attributes[(string) $__key] = $__value; }

$__name = (string) ($__attributes['name'] ?? '');
$__form = \Tempest\Container\get(\Lapis\Forms\FormRegistry::class)->get($__name);

// After a submission without JavaScript: errors, old input or the success message.
$__state = $__form !== null ? (\Tempest\Container\get(\Tempest\Http\Session\Session::class)->consume('lapis.form.' . $__name) ?? []) : [];
?><?php if ($__form === null): ?><!-- x-form: forms/{{ $__name }}.php not found --><?php else: ?>{!! \Tempest\Container\get(\Lapis\Forms\FormRenderer::class)->render($__form, $__attributes, $__state) !!}<?php endif; ?>
