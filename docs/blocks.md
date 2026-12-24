---
title: Editable content
description: Everything an editor changes on a page is a block. Blocks are written into templates with <x-block>, saved as drafts, published and kept in a history.
section: Building a site
order: 30
---

# Editable content

Everything an editor changes on a page is a block: a piece of text, formatted text, an image or a link. You write a block into a template with the `<x-block>` component, and its slot is the content the page shows until someone edits it.

```html
<x-block name="title" tag="h1">Welcome</x-block>
```

When an editor signs in, the block becomes editable on the page. Saving makes a draft that only editors see, and **Publish** makes it live.

## Editable blocks

Lapis has four block types. The `type` attribute chooses one, and plain text is the default:

```html
<x-block name="title" tag="h1">Default title</x-block>
<x-block name="lead" tag="p" placeholder="An opening sentence…" />
<x-block name="intro" tag="p" multiline>Plain text on several lines</x-block>
<x-block name="body" type="richtext"><p>Formatted text</p></x-block>
<x-block name="hero" type="image" class="hero" :src="$cms->asset('images/hero.jpg')" alt="…" />
<x-block name="cta" type="link" class="button" href="/contact">Write to us</x-block>
<x-block name="footer_note" global>© Lapis</x-block>   <!-- the same on every page -->
```

A block's content is stored per page. With the `global` attribute, one block is shared by the whole site, which suits a footer or an address. `placeholder` sets the hint shown to editors while a text block is empty, and an image block without a `src` renders nothing for visitors and a clickable placeholder for editors. Every other attribute (`class`, `id`, `style` and the rest) goes on the output element.

Add `help="…"` to a block, or to an `<x-repeat>`, to leave the editor a short instruction. It shows in a small note beside the block while an editor works on it, and it is never part of the HTML that visitors get:

```html
<x-block name="lead" tag="p" help="One sentence, at most 140 characters.">…</x-block>
```

Rich text is sanitized on the server with an allow-list (Symfony's HTML sanitizer), so only safe formatting reaches the page. Images are covered in [Images and media](images.md). To define custom block types, scaffold one with `./lapis make:block <name>` or register it from a [plugin](plugins.md#block-types-with-fields).

### Blocks in loops

In a `:foreach` loop, give the default content with the `:default` attribute instead of the slot, and give every block a name of its own:

```html
<li :foreach="$items as $n => $item">
    <x-block :name="'item_' . $n . '_title'" tag="h3" :default="$item['title']" />
</li>
```

> [!NOTE]
> Tempest does not hand the variables of a nested `:foreach` to a component's slot, so `$item` would be undefined inside the slot. `:default` takes plain text for built-in types and the block value for [plugin types](plugins.md#default-block-values).

When editors should add and remove the items themselves, use a repeatable list instead.

## Repeatable lists

A repeatable list is a list that editors can extend on the page: they can add, delete, reorder and duplicate its items. You write it with `<x-repeat>`, and the blocks inside it make up one item:

```php
<?php // pages/prices.php
$prices = [
    ['title' => 'Single session', 'price' => '€40'],
    ['title' => 'Pass (5 sessions)', 'price' => '€180'],
];
$colors = fn (array $data, int $i) => ['style' => '--c:' . ($data['color'] ?? '#ccc')];   // optional
?>
<x-repeat name="prices" tag="ul" item-tag="li" item-class="price" :items="$prices" :item-attributes="$colors">
    <x-block name="title" tag="h3">New item</x-block>
    <x-block name="price" tag="p">€0</x-block>
</x-repeat>
```

The `:items` are the default items until someone edits the list. Each inner `<x-block>` shows the item's value with the same key, and a new item shows the blocks' own slots. Inside an item, `$cms->item('key')` returns the item's other data, and the `:item-attributes` closure gives the attributes of each item. With the `global` attribute, the whole list is shared across every page.

The order of the items is a block itself, with drafts, publishing and history like any other. The fields are blocks named after the item, such as `prices.{id}.title`.

> [!WARNING]
> Write closures such as `$colors` in the setup block. In an attribute, Tempest reads the `>` of `=>` as the end of the tag. For conditions inside a slot, use `<?php if (…): ?>`, because an `:if` there can get lost.

## Page sections

With page sections, editors build a page from the section types you write: a hero, a block of text, testimonials, a call to action. On the page they add sections from a picker, move them up and down, duplicate and delete them, and edit their content in place. You write the list with `<x-sections>`:

```html
<x-layout>
    <x-sections name="body" :allow="['hero', 'text', 'testimonials', 'cta']" :max="12" :default="['hero', 'text']" />
</x-layout>
```

Every section type is a view component in the site's `components/sections/` folder, named `x-{type}.view.php`. It is written like a page file, and its setup block may set `$section` to a `Section`, which the picker shows:

```php
<?php // components/sections/x-hero.view.php
use Lapis\Sections\Section;

$section = new Section(
    label: 'Hero',
    description: 'A big headline, a short text and a button.',
    category: 'Intro',
    icon: '★',
);
?>
<section class="hero">
    <x-block name="title" tag="h1">A headline that says it all</x-block>
    <x-block name="lead" tag="p">One or two sentences under it.</x-block>
    <x-block name="cta" type="link" class="button" href="/contact">Get in touch</x-block>
</section>
```

Because a section type is a component, any page or layout can also show it on its own, without `<x-sections>`: `<x-hero />`. Its blocks then belong to the page, as any `<x-block>` there does. Set `$section` rather than returning it, because a `return` would end the component there. The other components in `components/` stay out of the picker.

A file without `$section` is a section type too, labelled after its name, so `x-call-to-action.view.php` is "Call to action". The texts of a `Section` may be translation keys, and its `icon` is an emoji or a character. The setup block works as a page file's does: its variables reach the template. A section template gets `$cms`, `$page`, `$site` and `$params`, not the page's own variables.

The `<x-block>`s in a section belong to that section, so every section has its own content, named after it, such as `body.{id}.title`. Every block type works there, and so does an `<x-repeat>`, such as the quotes of a testimonials section.

| Attribute | |
|---|---|
| `name` | The list's name, required. With `global`, one list is shared by every page. |
| `:allow` | The section types editors may add, in the picker's order. Without it, every type in `components/sections/` is allowed. |
| `:max` | The most sections the list takes. When it is full, the picker cannot add more. |
| `:default` | The sections of a page nobody has edited yet: `'hero'`, or `['type' => 'hero', 'title' => 'Welcome']` with the data its blocks show, as a repeat item's. |
| `tag`, `item-tag`, `item-class` | The elements of the list and of each section (`div` by default). Other attributes, such as `class`, go on the list. |

Visitors get the sections and nothing of the editor. Editors see a bar on the section under the pointer or the cursor, with its type, **Move up**, **Move down**, **New** (a section after this one), **Duplicate** and **Delete**, and an **Add section** button under the list, which is the empty state of a list without sections. The picker lists the allowed types by category, with a search: <kbd>Enter</kbd> adds the first type found and <kbd>Escape</kbd> closes it. A new section shows its blocks' default content, with the cursor in its first text.

The order of the sections is a block itself, so drafts, publishing, discarding, history and scheduled publishing work as they do for any other block. Each language of a page has its own sections, and a new translation starts with a copy of them. Publishing removes the content of deleted sections.

> [!NOTE]
> A section whose template was deleted, or whose type the list no longer allows, is not shown to visitors. Editors see a card in its place that says so and removes it. Nothing is lost until it is removed: restoring the template brings the section back.

## Publishing, history, preview

Changes stay drafts until an editor publishes them. The Drafts panel groups them by page with an inline diff against the live version (see [Reviewing changes and history](editor.md#reviewing-changes-and-history)), and you may publish or discard them page by page, or all at once. With `requireApproval: true` in `lapis.config.php`, editors submit drafts for an admin to review before they go live (see [Editorial approval workflow](editor.md#editorial-approval-workflow)).

### Scheduling

With "Schedule…", a page's drafts go live at a given time. When cron runs `schedule:run`, it checks every minute. Without cron, the first visitor's request after that time runs it, before the page cache.

### Expiry

A promotion or job posting can hide itself: set "Unpublish at" in the Page panel and save. At that time the page becomes a draft (404 for visitors, gone from the sitemap and menu), the page cache is flushed, and the change is in the audit log. Clear the field to cancel. `schedule:run` (or the next visit, without cron) does it, together with scheduled publishing. A page already hidden or deleted is simply forgotten.

### History

Every publish keeps a revision. For a text block, open the "History" button while editing it. For images and links, the button is "Earlier versions". Expanding a revision shows an inline diff against the published version or the previous revision (see [Reviewing changes and history](editor.md#reviewing-changes-and-history)), and restoring an old version makes a draft so you can look at it before publishing.

### Preview links

The Page panel makes a preview link: a signed URL, valid for 3 days. It shows the page with its drafts to anyone who has the link, without the editor and with `noindex`, so you can send it to someone who does not sign in.
