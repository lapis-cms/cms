---
title: Templates
description: Page files are Tempest views. Every template gets the page, the site's settings and the Lapis helpers, and a setup block at the top prepares its data.
section: Building a site
order: 20
---

# Templates

Page files are [Tempest](https://tempestphp.com) views. They use Tempest's syntax: `{{ }}` prints an escaped value, `{!! !!}` prints raw HTML, and attributes that start with a colon, such as `:foreach` and `:if`, control the flow.

Every template has these variables:

- `$page`: the current page, a read-only `Lapis\Content\Page` (`title`, `description`, `path`, `type`, `status`, `locale`, `translationGroup`, `publishedAt`, `createdAt`, `updatedAt`, `deletedAt`, `unpublishAt`, `url()`, `rawPath()`, `slug()`, `exists()`, `isPublished()`, `isTrashed()`, `with(...)`, `block('name')`, `text('name', 160)`, `date()`, `meta('key')`)
- `$site`: the global settings (`{{ $site->site_name }}`, `$site->get('menu', [])`)
- `$cms`: the helpers, such as `pages(under:, type:, order:, limit:, offset:, locale:)`, `paginate($items, perPage:, page:, param:, maxLinks:)`, `paginatePages(under:, type:, order:, perPage:, page:, param:, maxLinks:, locale:)`, `pageUrl($page, param:, preserve:)`, `find($path, locale:)`, `data()`, `item($key, $default)`, `asset()`, `importmap($entrypoints, $nonce)`, `setting()`, `title()`, `locale()`, `locales()`, `url($path, $locale)`, `alternates($page)`, `menu()`, `active()`, `request()`, `query()`, `htmx()`, `htmxTarget()`, `isEditor()`, `isEditing()`, `global()`, `imageVariant()`, `cacheTag(...$tags)`, `feed(title:, link:, description:, selfUrl:, language:)` and `nonce()`. The `order:` of `pages()` and `paginatePages()` takes `'newest'` (the default), `'oldest'`, `'title'`, `'sort'`, `'path'` or `'updated'`. `cacheTag()` tags the response for page cache invalidation, `feed()` returns a `Lapis\Seo\Feed` builder, `importmap()` returns an `HtmlString` with the import map tags, and `request()` returns the current Tempest `Request`.
- `$params`: the route parameters (`$params['slug']`)

## The setup block

The `<?php … ?>` block at the top of a template is its setup block. The variables you define there are available in the whole template, in the slot of `<x-layout>` too:

```php
<?php // pages/index.php
$posts = $cms->pages(under: 'blog', type: 'post', limit: 3);
?>
<x-layout>
    <x-post-card :foreach="$posts as $post" />
</x-layout>
```

The setup block is also where [page functions](page-functions.md) live: a loader for the template's data, or a function that answers a POST.

## Built-in components

Lapis ships these components:

- `<x-block>`: an [editable block](blocks.md)
- `<x-repeat>`: a [repeatable list](blocks.md#repeatable-lists)
- `<x-sections>`: [page sections](blocks.md#page-sections) editors pick and reorder from `components/sections/`
- `<x-form>`: a [form](forms.md) from `forms/`
- `<x-pagination :pages="$items" />`: previous, page number and next links for a `PaginatedData` result (renders nothing when everything fits on one page, keeps existing query parameters unless `preserve="false"`, and accepts `param`, `previous`, `next`, `label`, `class` and `hx-*` attributes)
- `<x-importmap />` or `<x-importmap entrypoint="admin" />`: the import map, CSS and modulepreload links ([Assets](assets.md))
- `<x-seo />`: title, description, canonical and Open Graph tags ([SEO](seo.md)). `title`, `description` and `image` can be overridden.

A component with the same name in the site's `components/` folder overrides the package's own.

### Your own components

Your components are `x-*.view.php` files in `components/`, and Tempest discovers them. Inside a component, read its attributes from the `$attributes` array:

```php
<?php // components/x-card.view.php
$cardTitle = $attributes['title'] ?? null;
?>
<article class="card">
    <h3 :if="$cardTitle">{{ $cardTitle }}</h3>
    <x-slot />
</article>
```

> [!WARNING]
> Tempest also hands the calling template's variables to the component. With `isset($title)`, a component would see the page's own `$title` and take it for an attribute. Read attributes from `$attributes` only.

## Menu from pages

In the Page panel, "Show in menu" and a menu label put a page in the menu. The order is set in the Pages panel, under "Menu order". In a template, `$cms->menu()` returns the items:

```html
<nav>
    <a :foreach="$cms->menu() as $item" :href="$item['url']" :aria-current="$item['active'] ? 'page' : null">{{ $item['label'] }}</a>
</nav>
```

While no page is marked, `$cms->menu()` returns the `menu` [setting](settings.md). To copy a page, use Duplicate in the Page panel: it makes a hidden copy with the same content.

## Translations

Every text Lapis shows to visitors and editors goes through Tempest's translator (its localization): the validation messages, the form texts, the login pages, the e-mails and the whole editor. A text has a key (`lapis.editor.publish`), and its message is in a `<name>.<locale>.yml` file (Lapis's and the plugins' `lang/messages.<locale>.yml`, the site's `app/localization.<locale>.yml`), in the [MessageFormat 2](https://messageformat.unicode.org) syntax. Lapis ships English and Hungarian. The `locale` of `lapis.config.php` picks the language, and a text with no message in it is shown in English.

Tempest finds every such file by itself. They are read in this order, and a later one wins:

1. Lapis's own (`lang/messages.en.yml`, `lang/messages.hu.yml` in the package),
2. the plugins' (in their `lang/`),
3. the site's, in `app/`: for a language Lapis does not ship, to change single texts, or for the site's own.

A site only needs its own file for what is missing, or for what should read differently:

```yaml
# app/localization.de.yml
lapis:
  common:
    required_field: "Pflichtfeld."
  editor:
    publish: "Veröffentlichen"
    count_drafts_published: |
      .input {$count :number}
      .match $count
        one {{{$count} Entwurf veröffentlicht.}}
        * {{{$count} Entwürfe veröffentlicht.}}
site:
  welcome: "Willkommen, {$name}!"
```

The keys and the English texts are in the package's `lang/messages.en.yml`. In PHP, translate with Tempest's function, `translate('site.welcome', name: 'Ada')` (`use function Tempest\Intl\translate`), in a template the same, with that `use function` at its top. Inside a component's slot (such as `<x-layout>` or `<x-block>`), call it with its namespace (`{{ \Tempest\Intl\translate('site.welcome', name: 'Ada') }}`), because Tempest does not carry `use function` imports into slots. Editor modules use `lapis.t('site.welcome', { name: 'Ada' })`. A label given to a field, a column or a panel is translated too, and one that is no key (a site's own `'Phone'`) is shown as it is.

The locale also sets `<html lang>`, `og:locale` and the date formats of the editor. For sites with content in more than one language, see [Multilingual sites](multilingual.md).
