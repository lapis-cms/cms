<?php

declare(strict_types=1);

namespace Lapis\Sections;

/**
 * A section type for <x-sections>: components/sections/x-{name}.view.php is its
 * template, and its setup block may set $section to this to describe it in the
 * editor's section picker. Being a view component, it also renders as <x-hero />.
 *
 *   <?php // components/sections/x-hero.view.php
 *   use Lapis\Sections\Section;
 *
 *   $section = new Section(
 *       label: 'Hero',
 *       description: 'A big headline, a short text and a button.',
 *       category: 'Intro',
 *       icon: '★',
 *   );
 *   ?>
 *   <section class="hero">
 *       <x-block name="title" tag="h1">A headline that says it all</x-block>
 *       <x-block name="cta" type="link" class="button" href="/contact">Get in touch</x-block>
 *   </section>
 *
 * Without a setup block the file is a section too, labelled from its name
 * (x-call-to-action.view.php → "Call to action"). Texts may be translation keys.
 */
final class Section
{
    /** What a section type's name (its file name) may be. */
    public const string NAME = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    /** Set by the registry from the file name (components/sections/x-hero.view.php → hero). */
    public string $name = '';

    /** The picker's texts: the label, what the section is for, the group it is listed in, and an icon (an emoji or a character). */
    public function __construct(
        public readonly string $label,
        public readonly string $description = '',
        public readonly string $category = '',
        public readonly string $icon = '',
    ) {}
}
