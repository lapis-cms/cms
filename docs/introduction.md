---
title: Introduction
description: See how PHP files become pages and how clients edit content without changing your layout.
section: Getting started
order: 10
---

# Introduction

Lapis is a PHP content management system (CMS) built on [Tempest](https://tempestphp.com). You write HTML and PHP templates and choose which parts your client can edit. Your client signs in and changes text and images directly on the page.

- **Building a site?** [Install Lapis](installation.md) and build [your first website](first-website.md).
- **Updating an existing site?** [Use the editor](editor.md) to preview and publish changes.
- **Giving a client access?** [Set up accounts and agree on who publishes](client-handover.md).

For example, `pages/hours.php` serves `/hours`. Put a block inside it and the bakery can update its opening hours while you keep the layout in code:

```html
<x-layout>
    <h1>Opening hours</h1>
    <x-block name="hours" tag="p">Tuesday to Saturday, 7 am to 2 pm</x-block>
</x-layout>
```

By default, Lapis stores content in SQLite and uploaded files in `storage/uploads/`. You can also use MySQL or PostgreSQL. Lapis loads JavaScript and CSS without a Node.js build step.

## A site's folders

A Lapis site is a Composer project. These are the folders you will work with:

```
assets/            JS, CSS, images: import map + versioned URLs
  js/ css/ images/ vendor/   (vendor: ./lapis importmap:require)
components/        x-*.view.php: Tempest view components
  sections/        page section types for <x-sections>
pages/             page templates, route handlers and special files such as _404.php
data/              data tables (data/products.php)
forms/             forms (forms/contact.php)
app/               optional: the site's own classes (App\ namespace), texts (localization.de.yml)
storage/
  content/         lapis.sqlite (pages, blocks, settings, users)
  cache/           views, page cache, route cache, Tempest internal cache
  uploads/         uploaded files
  logs/            lapis-YYYY-MM-DD.log
public/index.php   Lapis::web(dirname(__DIR__))->run();
lapis              console: Lapis::console(__DIR__)->run();
lapis.config.php   settings schema, page types, locale
importmap.php      modules
help.md            optional: editor instructions shown in the Help panel (editorHelp)
```

## Editing on the page

After signing in at `/_lapis/login`, use the floating toolbar to preview and publish block edits. These edits start as drafts. Other actions, such as moving a page to the trash, take effect immediately. See [Editable content](blocks.md) and [The editor and users](editor.md).

## Where to go next

- [Recipes](recipes.md) walks through common tasks, from a price list to a multilingual site.
- [Routing](routing.md) and [Templates](templates.md) explain how files become pages.
- [Editable content](blocks.md) shows what editors can change, and how it is published.
- [Page functions](page-functions.md) covers loaders, forms and JSON in the page file.
- [Multilingual sites](multilingual.md) explains prefixed URLs, translated slugs and per-language content.
- [MCP server](mcp.md) connects AI assistants over OAuth 2.1 or local stdio with draft-first edits.
