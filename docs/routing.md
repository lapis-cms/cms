---
title: Routing
description: The files in pages/ are the routes. A file's path is its URL, brackets make parameters, and page types choose the template of a page.
section: Building a site
order: 10
---

# Routing

In Lapis, you do not register routes. The files in `pages/` are the routes, as in Next.js: a file's path is its URL, `[name]` in a file name is a parameter, and `[...name]` takes the rest of the path.

```
pages/
  index.php            /
  contact.php          /contact
  blog/
    index.php          /blog
    [slug].php         /blog/{slug}
```

You can list the routes of a site, with their methods and middleware, at any time:

```bash
./lapis routes
```

## Files and URLs

The following table shows every kind of route file:

| File | URL | Note |
|---|---|---|
| `pages/index.php` | `/` | static |
| `pages/contact.php` | `/contact` | static |
| `pages/blog/index.php` | `/blog` | static |
| `pages/blog/[slug].php` | `/blog/{slug}` | needs a page record |
| `pages/blog/[slug].post.php` | the same | for pages of type `post` |
| `pages/docs/[...path].php` | `/docs/…` | catch-all, needs a page record |
| `pages/_types/landing.php` | any path | template of `landing` pages |
| `pages/_404.php` | (none) | 404 page |
| `pages/_maintenance.php` | (none) | 503 page while `./lapis down` is active |

Files and folders whose name starts with `_` are never routes. Lapis uses them for special files, such as `_404.php`, `_maintenance.php`, `_types/` and [`_middleware.php`](middleware.md).

## How a URL finds its file

When a request comes in, Lapis looks for the most specific file first. Static routes win over `[param]` routes, those win over `[...catchall]` routes, and longer paths win over shorter ones.

A static route needs no record in the database. One is created when an editor first changes something on the page.

A dynamic route only matches when there is a page record for the path. Visitors see published pages, editors see pages of any status. When a page record has no route file of its own, `_types/{type}.php` renders it, if that template exists.

On multilingual sites, Lapis strips the language prefix before matching `pages/` and resolves dynamic pages per language (see [URLs and translated slugs](multilingual.md#urls-and-translated-slugs)). Alongside your routes, Lapis also registers a built-in `/up` [health check](deploy.md#health-check-up) endpoint.

### Page types

Every page has a type, `page` by default. The types are declared in [`lapis.config.php`](settings.md), and editors choose one when they create a page. For a dynamic match, Lapis picks the template in this order:

1. `[slug].{type}.php`, next to the matching route,
2. `_types/{type}.php`,
3. `[slug].php`.

> [!WARNING]
> A second dot in a file name always names a page type. `[slug].post.php` renders the pages of type `post`. A static file with an extension in its URL is fine, though: `feed.xml.php` answers `/feed.xml`.

## One page, its own template

To give a single page its own template, create a file with its slug, such as `pages/about.php`. To give a group of pages a shared template, give them a type and create `[slug].{type}.php` or `_types/{type}.php`.

Some pages have no page record at all, for example a product page built from a [data table](data.md). Such a template uses a `#[Get]` loader, which decides whether the page exists. See [Page functions](page-functions.md#loaders-and-data-driven-pages). A page file may also answer POST and other methods, or be a route file without a template, such as a feed or an API.
