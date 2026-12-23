---
name: lapis
description: Building and changing a Lapis CMS site: pages and routes, templates and components, editable blocks, data tables, forms, middleware, plugins, the ./lapis console. Use in a project with a lapis.config.php, or when Lapis is named.
---

<!-- Written by ./lapis skill:install from lapis/cms, and replaced on the next install. Keep the site's own notes for agents in AGENTS.md. -->

# Lapis

A Lapis site is a Composer project on Tempest PHP: the files in `pages/` are the routes, editors change `<x-block>`s on the page itself, the content lives in SQLite (`storage/content/lapis.sqlite`), or in MySQL or PostgreSQL with `DB_CONNECTION` in `.env`.

## Where the truth is

- **The docs of the installed version:** `vendor/lapis/cms/docs/*.md`. Read the page for the task before writing code. They are short. Online, for another version: https://lapis-cms.dev/llms.txt.

  | Task | Doc |
  |---|---|
  | a URL, a page file, `[param]`, page types | `routing.md` |
  | `$page`, `$site`, `$cms`, components, menu, translations | `templates.md` |
  | editable content, `<x-repeat>`, `<x-sections>`, publishing, undo/redo | `blocks.md` |
  | images, media library | `images.md` |
  | settings in `lapis.config.php` | `settings.md` |
  | CSS, JS, npm packages, htmx | `assets.md` |
  | SEO, JSON-LD, sitemap, redirects, sharing image, RSS/Atom feeds, WCAG contrast checks | `seo.md` |
  | locales, URL prefixes, translations, hreflang | `multilingual.md` |
  | loaders, POST, JSON, route files, `validate()`, `data-lapis-fragment` | `page-functions.md` |
  | tables in `data/`, Tempest models | `data.md` |
  | forms in `forms/`, conditional fields, steps, file uploads, captcha, GDPR, visual builder | `forms.md` |
  | `_middleware.php`, auth, cache rules, CORS | `middleware.md` |
  | plugins, events, outgoing webhooks, editor modules, official plugins | `plugins.md` |
  | editor, users, roles, audit log | `editor.md` |
  | `./lapis` commands, migrations, backups | `console.md` |
  | MCP server (local stdio & remote HTTP for AI agents) | `mcp.md` |
  | e-mail configuration | `email.md` |
  | tests | `testing.md` |
  | going live, `/up` health check, offsite backups, static export, 2FA, IP allow-list, CSP nonces | `deploy.md`, `security.md` |

- **The site itself:** `./lapis routes` (which file answers a URL, its methods and middleware), `./lapis plugins`, `./lapis data:status`, `./lapis doctor`, `./lapis mcp` (stdio MCP server, `./lapis mcp:config --write` sets up `.mcp.json`). `./lapis` lists every command.

## Gotchas no file tells you

- **Attributes in components:** read them from `$attributes` (`$attributes['title'] ?? null`). Tempest hands the calling page's variables to the component too, so `isset($title)` sees the page's `$title`.
- **The attribute goes before `fn`/`function`:** `return #[Get] function () {…}`. PHP refuses `#[Get] return …`.
- **A second dot in a file name is a page type:** `[slug].post.php` renders pages of type `post`. A static name with an extension is fine (`feed.xml.php` → `/feed.xml`).
- **Dynamic routes need a page record**, unless the template has a `#[Get]` loader. Then the loader decides, and `null` is a 404. List the parameters with `#[Paths]` for the sitemap.
- **Blocks inside a `:foreach`:** give the default with `:default="$item['title']"`, not in the slot (Tempest does not pass loop variables into a component's slot). Name them per item: `:name="'item_' . $n . '_title'"`.
- **Closures for attributes go in the setup block** (`<?php … ?>` at the top): inside an attribute, Tempest reads the `>` of `=>` as the end of the tag. In a slot, write conditions as `<?php if (…): ?>`, because an `:if` there can get lost.
- **Protection goes in `_middleware.php`**, never in the setup block: middleware runs before the page cache, the setup block only on rendering, so a cached page would skip it. An own `HttpMiddleware` class gets `#[SkipDiscovery]`, otherwise Tempest runs it on every request.
- **POST and friends come only from this site** (`Sec-Fetch-Site`). A webhook needs `#[CrossSite]` and its own check (`Webhook::verify()`). Another site's browser needs a `Cors` middleware, and a program `#[ApiKey('ENV_NAME')]`.
- **Secure origin, locally too:** browsers only send `Sec-Fetch-*` headers on secure origins (`http://localhost:8000` with `php -S` counts, any `*.test` or live domain needs HTTPS), otherwise every POST is refused.
- **Partial htmx answers:** mark an element with `id="…" data-lapis-fragment` so an htmx request targeting it gets only that element (with 422 validation errors too).
- **No Node, no CDN:** npm packages come with `./lapis importmap:require <name>` into `assets/vendor`. Reference files with `$cms->asset('images/x.jpg')` so they get a hashed URL.
- **Texts are keys of Tempest's translator:** `translate('lapis.common.required_field')`, messages in MessageFormat 2 in `lang/messages.<locale>.yml` (Lapis and plugins) or `app/localization.<locale>.yml` (the site's own and its overrides). Inside component slots (`<x-layout>`, `<x-block>`), call `\Tempest\Intl\translate(…)` fully qualified because `use function` imports do not reach slots.
- **Custom `SchemaOrg(properties: …)` replaces the default map:** include `'name' => 'site_name'`, otherwise the JSON-LD block is omitted.
- **Output:** `{{ }}` escapes, `{!! !!}` does not. A plugin block's `render` escapes what it outputs.
- **In production, guests get pages from the page cache:** `./lapis cache:clear` after changing templates there (`./lapis deploy` does it).

## Done means

- `./lapis routes` shows the new or changed route with the file you meant.
- The page answers over HTTPS, signed out and signed in (`/_lapis/login`), and its blocks are editable.
- The site's tests pass (`vendor/bin/pest`, with the helpers of `Lapis\Testing\LapisTestCase`, see `testing.md`).
- Before going live, `./lapis doctor` has no ✗.
