---
title: Multilingual sites
description: Set up languages, translate page addresses and content, and let editors switch between translations.
section: Building a site
order: 80
---

# Multilingual sites

You can use the same templates and routing rules for all languages. Each language has its own pages, editable blocks and translated settings. You can include a language code in the URL, such as `/en/contact`.

## Enabling it in `lapis.config.php`

A single-language site only sets `locale`. To make a site multilingual, add `locales` with more than one `code => display name` entry:

```php
<?php // lapis.config.php
use Lapis\LapisConfig;
use Lapis\Settings\Fields\{Color, Menu, Text};

return new LapisConfig(
    locale: 'hu',
    locales: [
        'hu' => 'Magyar',
        'en' => 'English',
    ],
    prefixDefaultLocale: false,
    editorLocale: 'en',
    linkTranslations: false,
    settings: [
        'site_name' => new Text('Site name', default: 'Lapis', translatable: true),
        'menu' => new Menu('Main menu', translatable: true),
        'accent' => new Color('Accent color', default: '#c2410c'),
    ],
);
```

- `locale`: the default content language (must be a key in `locales` when `locales` is set).
- `locales`: content languages as `code => name`. Codes must match `xx` or `xx-yy` (such as `'en'` or `'pt-br'`), with non-empty display names.
- `prefixDefaultLocale` controls whether the default language appears in URLs.
  - **`false` (default):** Use `/` and `/contact` for the default language, and `/en` and `/en/contact` for English. A request for `/hu/contact` redirects permanently (`301`) to `/contact` when Hungarian is the default.
  - **`true`:** Every language has a prefix, such as `/hu` or `/en`. For `GET /`, Lapis checks `Accept-Language` and redirects to the closest match (`302` with `Vary: Accept-Language`). If no language matches, it uses `locale`.
- `editorLocale`: fixes the language of the editor toolbar, panels and messages (`null` by default, which uses `locale`). Switching the content language while editing never changes the editor UI language.
- `linkTranslations`: `false` by default. When `false`, switching languages goes straight to the target language's home page (`/` or `/{locale}`). Set it to `true` to enable 1-to-1 page matching, per-page `hreflang` and `xhtml:link` alternates, and the editor's link/unlink UI.

## URLs and translated slugs

### Static pages

Static route files in `pages/` (such as `pages/contact.php`) have a fixed file path, so every language uses that same path with its own language prefix:

```text
/contact        (default locale, when prefixDefaultLocale is false)
/en/contact     (English)
```

When `prefixDefaultLocale` is `true`, the default language is prefixed as well (`/hu/contact` and `/en/contact`). Each language keeps its own block content and page record once edited.

### Dynamic pages and `_types/`

Dynamic routes (`pages/blog/[slug].php`) and type templates (`pages/_types/{type}.php`) resolve per language from stored page records, so each translation can have its own translated slug:

```text
/rolunk         ->  /en/about
/blog/udvozlet  ->  /en/blog/hello
```

> [!NOTE]
> When a published page's path or language changes, Lapis automatically creates a `301` redirect from its old URL (including its prefix) to the new one. See [SEO](seo.md#redirects).

## Blocks and global blocks

Page blocks (`<x-block name="...">`) belong to the page in that language, so editing a block in one language never overwrites another.

Global blocks (`<x-block name="..." global>`) are stored per language too: under the `global` scope in the default language, and `global:{locale}` (for example `global:en`) in other languages.

Neither `<x-block global>` nor `$cms->global('name')` falls back to the default language's saved content. When a global block has not been filled in for the current language, Lapis renders the template's own slot or `default` value instead.

## Translatable settings

In `lapis.config.php`, pass `translatable: true` to any field from `Lapis\Settings\Fields` whose value should vary per language:

```php
'site_name' => new Text('Site name', default: 'Lapis', translatable: true),
'menu' => new Menu('Main menu', translatable: true),
'social' => new Rows('Social links', fields: [
    'label' => new Text('Name'),
    'url' => new Url('URL'),
], translatable: true),
```

- Fields without `translatable: true` (such as colours or logos) share one value across the whole site.
- For `Rows`, set `translatable: true` on the `Rows` field itself rather than on its sub-fields.
- In templates, `$site->site_name` and `$site->get('site_name')` read the current language automatically. If a translatable setting is left empty in a non-default language, it falls back to the default language's value, and then to the field's `default`. Clearing a value in a non-default language restores that fallback.

## Localized forms

Editable form labels, help texts, the submit button and the success message are stored as global blocks (`form.{name}.*`), so each language keeps its own texts automatically.

On multilingual sites, `<x-form>` adds a hidden `_locale` field with the active language. When a visitor submits a form, `FormController` switches to the posted `_locale` (falling back to the `Referer` URL's language prefix when omitted), so validation errors, translated messages and the success message answer in the visitor's language.

## Template helpers

`$cms` provides helpers for the current language, links and queries:

```html
<!DOCTYPE html>
<html lang="{{ $cms->locale() }}">
<head>
    <meta charset="utf-8">
    <x-seo />
</head>
<body>
    <nav aria-label="Main">
        <a :foreach="$cms->menu() as $item" :href="$item['url']" :aria-current="$item['active'] ? 'page' : null">
            {{ $item['label'] }}
        </a>
    </nav>

    <nav aria-label="Language">
        <a :foreach="$cms->alternates() as $alt" :href="$alt['url']" :hreflang="$alt['locale']" :aria-current="$alt['current'] ? 'true' : null">
            {{ $alt['name'] }}
        </a>
    </nav>
</body>
</html>
```

| Helper | What it does |
|---|---|
| `$cms->locale()` | Returns the active content language code (e.g. `'hu'`). |
| `$cms->locales()` | Returns configured languages as `['hu' => 'Magyar', 'en' => 'English']`. |
| `$cms->url($path, $locale = null)` | Prefixes an internal path for `$locale` (default: current language), preserving query strings and `#fragments`. External URLs and `#` links are returned unchanged. |
| `$cms->alternates(?Page $page = null)` | Returns every configured language as `['locale', 'name', 'url', 'current', 'exists']` for `$page` (default: current page). When a translation is missing or unpublished for guests, `exists` is `false` and `url` points to that language's home page. |
| `$cms->pages(..., ?string $locale = null)` | Queries pages in the current language by default. Pass `locale: 'en'` for one language or `locale: 'all'` for all languages (`paginatePages()` and `find()` accept `locale:` too). |
| `$cms->menu(?string $setting = 'menu')` | Builds the menu from published pages marked "Show in menu" in the current language, falling back to `$setting` when none are marked. |

## In PHP code

Plugins, page functions and site code can inject `Lapis\Locale\LocaleContext` to read or change the active content language:

- `current()`, `default()`, `isDefault(?string $locale = null)`, `isMultilingual()` and `locales()` inspect the configured languages and active locale.
- `url(string $path, ?string $locale = null)` prefixes internal paths, `stripPrefix(string $path)` splits a leading locale segment, and `globalScope(?string $locale = null)` returns `'global'` or `'global:{locale}'`.
- `switch(string $locale)` changes the active locale and syncs Tempest's translator, and `runInLocale(string $locale, Closure $callback)` runs a callback in another language before restoring the previous locale.

## SEO

`<x-seo />` outputs the multilingual tags search engines and social platforms expect:

- **`hreflang` links**: `<link rel="alternate" hreflang="..." href="...">` for each published translation (and visible static page), plus `hreflang="x-default"` pointing to the default language's URL (or its home page). Draft translations are never exposed to visitors or search engines.
- **Open Graph locales**: `og:locale` for the current language (such as `hu_HU` or `en_US`) and `og:locale:alternate` `<meta>` tags for each published alternate language.
- **Sitemap**: `/sitemap.xml` includes published pages across every configured language and adds `<xhtml:link rel="alternate" hreflang="..." href="..."/>` elements (including `x-default` when the default language is published) whenever a page has at least two visible language versions.

Set `BASE_URI` in `.env` so `hreflang` links and `/sitemap.xml` use full absolute URLs. See [SEO](seo.md#addresses-sitemap-robots).

## Linking translations (optional)

By default (`linkTranslations: false`), switching languages in `$cms->alternates()` or the editor toolbar goes straight to the target language's home page (`/` or `/{locale}`). Most multilingual sites do not need 1-to-1 page matching, and keeping it off keeps the editor simple.

Set `linkTranslations: true` in `lapis.config.php` when you want per-page translation matching:

- `$cms->alternates()` points to each page's linked translation (falling back to the target language's home page when missing).
- `<x-seo />` and `/sitemap.xml` emit per-page `hreflang` and `xhtml:link` alternates for every linked translation (with `linkTranslations: false`, only the home page emits them).
- The editor toolbar shows translation status dots and opens the **Create translation** modal for missing translations, the **Pages** panel shows translation status pills, and the **Page** panel adds a **Translations** section to link or unlink pages.

## Outdated translations

With `linkTranslations: true`, Lapis flags a translation as **Outdated** when the default language page of its group was published after the translation was. A page's last change is its newest published block, or else the time it was published or created. Both draft and public translations can be outdated, and the default language page never is.

- The toolbar language switcher and the **Pages** panel mark an outdated translation with an amber ring and the hint "Outdated: default language updated since last publish".
- The **Pages** panel shows an **Outdated** badge on the page, and an **Outdated** filter chip appears while any translation is outdated.
- Publishing the translation makes it newer than its source, so the flag clears on its own.
- `GET /_lapis/api/pages?stale=1` lists only outdated translations. Every page in `GET /_lapis/api/pages` carries `stale` (boolean) and `source_updated_at` (a Unix timestamp of the default language page's last change, or `null`).

Single-language sites never have outdated translations.

## Editor workflow

- **Toolbar language switcher**: shows the active language code with status dots for each configured language (public, hidden or missing). Choosing an existing translation switches to it, and choosing a missing one opens the **Create translation** modal.
- **Create translation modal**: creates a translation from the current page with its own title and slug (static pages keep their file path). **Copy blocks from …** is checked by default so editors start from the existing layout and blocks. New translations stay hidden (draft) until published in the Page panel.
- **Pages panel**: adds language tabs to filter the page list and menu order per language, shows status pills for each page's other languages, and lets you choose a language when creating a new page.
- **Linking and unlinking**: in the Page panel under **Translations**, editors can create a missing translation, **Link** an existing unlinked page in another language, or **Unlink** a translation from the group. Static pages match automatically by file path.
- **Settings panel**: translatable fields display the active language badge (such as `EN`). Editing settings saves translatable fields for the active language while keeping shared fields global.
- **Editor UI vs content language**: `editorLocale` keeps the toolbar and panels in one language even while editors switch between content languages.

Connected AI assistants can also duplicate pages across languages and find outdated translations over [MCP](mcp.md#built-in-tools) with `page_duplicate_locale`, `translations_stale` and the `translate-missing` [prompt](mcp.md#built-in-resources-and-prompts).
