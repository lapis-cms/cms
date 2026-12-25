---
title: SEO
description: Control how pages appear in search results and social previews. Check accessibility and manage redirects.
section: Building a site
order: 70
---

# SEO

Open **Page** to review the title and description that search engines and social networks can use. Lapis takes these values from the page and your global settings.

Lapis also generates a canonical URL (the preferred address for a page), Open Graph tags for sharing, structured data and a sharing image. It maintains a sitemap and redirects visitors when you move a page.

## In the page head

Put `<x-seo />` into the `<head>` of your layout:

```html
<head>
    <meta charset="utf-8">
    <x-seo :title="$title" />
    <x-importmap />
</head>
```

It writes the title, the description, the canonical address, the robots tag, and the Open Graph and Twitter tags. `title`, `description` and `image` can be overridden with attributes. On multilingual sites, `<x-seo />` also outputs `hreflang` alternates and `og:locale:alternate` tags, and `/sitemap.xml` adds `<xhtml:link>` entries (see [Multilingual SEO](multilingual.md#seo)).

### Structured data

`<x-seo />` also writes JSON-LD:

- on the home page, `WebSite` and `Organization`, from the settings,
- on subpages, a `BreadcrumbList`,
- on posts (the page types listed in `articleTypes`), a `BlogPosting`.

To describe the site as a different schema.org type, set it in the config:

```php
// lapis.config.php
use Lapis\Seo\SchemaOrg;

schema: new SchemaOrg(
    type: 'LocalBusiness',
    properties: ['name' => 'site_name', 'telephone' => 'phone'],
    extra: ['priceRange' => '€€'],
),
```

By default, `SchemaOrg` maps `name`, `telephone`, `email`, `address`, `logo` and `image` from the settings `site_name`, `phone`, `email`, `address`, `logo` and `og_image`. Passing `properties:` replaces that map (keep `'name'`, because the block is only written when `name` has a value), and `extra:` adds fixed values.

## Per page

In the Page panel, under "Search engines and sharing", editors set an SEO title, a sharing title and text, the canonical address, `noindex` and `nofollow`, and whether the page is left out of the sitemap.

## Addresses, sitemap, robots

Absolute URLs are only built from `BASE_URI` in `.env`. Without it, they stay relative.

> [!NOTE]
> Lapis never builds an absolute URL from the request's `Host` header. Through the page cache, such a URL would reach every later visitor.

`/sitemap.xml` lists the public pages, without hidden, `noindex`, excluded and middleware-protected pages.

`/robots.txt` disallows everything outside production. In production, you may add your own lines:

```php
// lapis.config.php
robots: ['Disallow: /search'],
```

## Feeds

Create a route file such as `pages/feed.xml.php` and return an RSS 2.0 or Atom 1.0 response from `$cms->feed()`:

```php
<?php

declare(strict_types=1);

return fn ($cms) => $cms->feed()
    ->fromPages($cms->pages(under: 'blog', limit: 20))
    ->rssResponse();
```

`$cms->feed()` pre-fills the feed title, description, link, self URL and language from the site settings, `BASE_URI` and current locale. Call `->atomResponse()` for Atom 1.0, or `->toRss()` and `->toAtom()` for the XML string.

To build a feed from custom data or override the defaults, use `Lapis\Seo\Feed::make()`:

```php
use Lapis\Seo\Feed;

return fn () => Feed::make(
    title: 'Changelog',
    link: 'https://example.com/changelog',
    description: 'Product updates',
    selfUrl: 'https://example.com/changelog.xml',
    language: 'en',
)
    ->item(
        title: 'v1.2',
        link: 'https://example.com/changelog/1-2',
        published: '2026-12-15 12:00:00',
        summary: 'RSS and Atom feed helper.',
        author: 'Ada Lovelace',
    )
    ->atomResponse();
```

`item()` accepts `title`, `link`, and optional `id`, `published`, `updated`, `summary`, `content` and `author`. To construct entries ahead of time, build `Lapis\Seo\FeedItem` objects and append them with `withItem(FeedItem $item)` or `withItems(iterable $items)`.

`fromPages()` skips unpublished drafts, resolves each page URL against `BASE_URI` (or an explicit base URL), reads the entry author from `$page->meta('author')` when set, and can include a block as full HTML content via `contentBlock: 'body'`.

## Redirects

When a page's path changes, the old address answers with a 301 to the new one, by itself. Manual redirects and the 404 log, with suggestions for each missing address, are in the toolbar under SEO.

## Sharing image, IndexNow, checks

### Sharing image

When a page has no sharing image of its own, Lapis makes one: a 1200×630 PNG with the page's title. Set its colours, or switch it off, in the config:

```php
// lapis.config.php
ogImage: new OgImageStyle(background: '#23398c', color: '#eef1fc', accent: '#9fb0f3'),
// or: ogImage: false,
```

### IndexNow

On publishing, Lapis sends the changed pages to search engines with IndexNow. This only happens in production, with an HTTPS `BASE_URI`. To switch it off, set `indexNow: false`.

### Checks

The SEO panel's "This page" tab groups page checks into two sections:

- **SEO** checks the length of the title and the description, a single `h1`, the order of the headings, images without alt text, the JSON-LD and duplicate titles.
- **Accessibility** checks the rendered page on the server. Review these items:
  - Page language (`<html lang>`) and a `<main>` landmark.
  - Missing image descriptions or filenames used as `alt` text. Decorative images can use `alt=""`.
  - Empty headings, skipped heading levels, unnamed links or buttons, and form fields without labels.
  - Colour contrast below the WCAG AA threshold of 4.5:1 in inline styles and site colour settings.

In PHP code or tests, `Lapis\Seo\AccessibilityChecker::analyze(string $html, ?array $siteColors = null)` runs the same accessibility checks on any HTML string. For color calculations on their own, `Lapis\Seo\Contrast` exposes `AA_NORMAL` (`4.5`), `AA_LARGE` (`3.0`), `parse()`, `luminance()`, `ratio()`, `passes()` and `extractInlinePair()`.
