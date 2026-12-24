---
title: Introduction
description: Lapis is a PHP CMS with file-based routing and in-place editing, built on Tempest. Editors change the content on the page itself, developers write plain templates.
section: Getting started
order: 10
---

# Introduction

Lapis is a PHP CMS built on [Tempest](https://tempestphp.com). You write HTML and PHP templates and choose which parts your client can edit. Your client signs in and changes the text and images on the page itself.

For example, `pages/hours.php` serves `/hours`. Put a block inside it and the bakery can update its opening hours while you keep the layout in code:

```html
<x-layout>
    <h1>Opening hours</h1>
    <x-block name="hours" tag="p">Tuesday to Saturday, 7 am to 2 pm</x-block>
</x-layout>
```

Start with [Installation](installation.md), then build [your first website](first-website.md) for Crumb Bakery.

The content lives in a single SQLite file (MySQL and PostgreSQL work too). JavaScript and CSS come through an import map, so a Lapis site needs neither Node nor a build step, and it runs on plain PHP hosting.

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
