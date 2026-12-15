# Changelog

All notable changes to Lapis. The project follows [semantic versioning](https://semver.org): from 1.0 on, what [the API review](docs/api-review.md) lists as public only changes in compatible ways within a major version.

## Unreleased

- Page sections: `<x-sections name="body" :allow="[…]" :max="…" :default="[…]" />` lets editors build a page from the section types in `components/sections/x-{type}.view.php` (view components whose setup block may set `$section = new Lapis\Sections\Section(…)` with the picker's label, description, category and icon). Being components, they also work on their own in any page or layout, such as `<x-hero />`. They add sections from a searchable picker, move, duplicate and delete them on the page. The list is a `sections` block, so drafts, publishing, history and languages work as for any block. Sections of a type that is gone or not allowed are hidden from visitors and shown to editors as a card they can remove.
- Two-factor sign-in (TOTP, RFC 6238) with recovery codes: set up in the editor's new Account panel (QR code made on the server, setup key, confirmation code, ten single-use recovery codes to copy or download). The password step starts a short-lived challenge instead of a session; a code works once, one step of clock drift is accepted, and wrong codes are throttled like wrong passwords. Admins see a `2FA` badge in the Users panel and can reset it; `./lapis user:reset-2fa <email>` does the same from the console. `twoFactorIssuer` in `lapis.config.php` names the account in authenticator apps. New tables `user_factors` and `user_recovery_codes` (schema step 14).
- `Auth::attempt()` returns `false` for an account with two-factor on until the code is given (`Auth::challenge()`, `Auth::completeChallenge()`); `Auth::users()` has a `two_factor` flag.
- Offsite backups: `backupOffsite` in `lapis.config.php` uploads every backup to S3-compatible storage (`Lapis\Backup\S3Target`: AWS S3, Cloudflare R2, MinIO, Backblaze B2, …, signed with SigV4, no SDK) or over SFTP (`Lapis\Backup\SftpTarget`), keeping `backupKeep` automatic backups there too. `./lapis backup:push <name>`, `./lapis backup --offsite=false`, a `doctor` check, and the `Lapis\Backup\OffsiteTarget` interface for targets of your own.
- `Lapis\Events\BackupCreated` is dispatched after every backup.
- Static export: `./lapis export [--output=dist] [--base-url=https://example.com] [--clean]` renders the public site (pages in every language, `#[Paths]` pages, `feed.xml`-style routes, `sitemap.xml`, `robots.txt`, `404.html`) and copies `public/` and the uploads into a folder for any static host. See [Deploying](docs/deploy.md#static-export).

## 1.1.0 – 2026-12-14

- `PageRendered::addToHeadStart()` and `PageRendered::addToBodyStart()` insert HTML immediately after the opening `<head>` and `<body>` tags (for Consent Mode, GTM, and similar plugins).
- Successful, non-spam form submissions now set `data-lapis-form-submitted="<name>"` on `.lapis-form` and send `HX-Trigger: {"lapis:form-submitted":{"form":"<name>"}}` on htmx responses.

## 1.0.0 – 2026-12-01

The first release.

### Sites

- File-based routing: static routes, `[param]`, `[...catchall]`, page types (`[slug].post.php`, `_types/`), `_404.php`, `_maintenance.php`.
- Editing on the page: text, rich text, image and link blocks, global blocks, repeatable lists (`<x-repeat>`), drafts, publishing per page, history, scheduled publishing, preview links; a toolbar instead of an admin area; works on phones.
- Images: the place sets the size (variants in WebP, focus point), named sizes, a media library.
- Global settings (with a `Time` field and rows of typed sub fields), a menu from the pages, texts through Tempest's translator (MessageFormat 2 with real plurals, English and Hungarian shipped, a site's own and its overrides in `app/localization.<locale>.yml`).
- SEO: titles, descriptions, canonical, Open Graph, JSON-LD, sitemap, robots, redirects with a 404 log, automatic sharing images, IndexNow, page checks.
- Assets through an import map with versioned URLs; packages from jsDelivr with an integrity hash.
- A starter site: `composer create-project lapis/app`.

### Data and code

- Data tables (`data/*.php`), schemaless collections (`documents: true`), Tempest models and migrations in `app/`.
- Forms (`forms/*.php`) with spam protection, submissions, e-mail notification and webhooks. A captcha is optional (`captcha:` in `lapis.config.php`, the `Lapis\Forms\Captcha` interface): Cloudflare Turnstile, hCaptcha, Google reCAPTCHA (v2 and v3) and Friendly Captcha are built in, each with its keys in `.env`; a captcha service that does not answer loses no submission.
- Page functions: `#[Get]` loaders, `#[Post]`, `#[Put]`, `#[Patch]`, `#[Delete]`, `#[Query]`, route files, `#[Cached]`, `#[Paths]`, `validate()`, `#[CrossSite]`, `#[ApiKey]`, `Webhook::verify()`. A part marked `data-lapis-fragment` is the whole answer to an htmx request that targets it (a form, a search, "More posts"), with the function's result and errors.
- Middleware per folder (`_middleware.php`): `BasicAuth`, `Cache`, `Cors`, `Headers`, `NoIndex`, `RateLimit`, `RequireEditor`, `RequireRole`, `Skip`.
- Plugins: settings, block types, page types, middleware, tables, pages, texts (their own `lang/messages.<locale>.yml`) and view components (`components/`), events (`AssetsCompiling` and `DoctorChecking` for build steps and checks of their own, `PageRendered::addToHead()` and `addToBody()` to add to a page). A mistake in a plugin's own code (a name that is no slug, a name another plugin took) throws the unchecked `Lapis\SiteCodeWasInvalid`. Block types edited with settings fields (`BlockType(fields: …)`) and settings panels (`Extend::panel()`) need no JavaScript; editor modules (`lapis.registerPanel`, `lapis.registerBlockType`) for a UI of their own. Seven official plugins ship alongside the core: `lapis/opening-hours`, `lapis/cookie-consent`, `lapis/link-check`, `lapis/map`, `lapis/search`, `lapis/stats` and `lapis/tailwind` (directory at [lapis-cms.dev/plugins](https://lapis-cms.dev/plugins)).
- `Lapis\Testing\LapisTestCase` for a site's own tests.
- A skill for coding agents: `./lapis skill:install` (`.agents/skills/lapis/`, the open Agent Skills format), pointing to the docs of the installed version.

### Running a site

- A choice of database: SQLite by default, MySQL 8 or PostgreSQL with `DB_CONNECTION` in `.env`. Every test runs on all three. A backup from any of them restores into any of them, which is also how a site moves to another database.
- Roles (admin, editor), user management, an audit log; password reset by e-mail when mail is set up.
- `./lapis` commands for setup, users, backups, media, deploy checks (`doctor`), maintenance; Tempest's own under `./lapis tempest`.
- Security reviewed twice before the release: stored XSS through block types, open redirects, the allow-list SVG cleaner, import map integrity, safer backup restores, web server samples that never run uploads.

### Built on Tempest

Lapis uses Tempest's own parts wherever Tempest has one:

- its migrations for Lapis's tables, the plugins' and the site's (`./lapis migrate:status`, `migrate:up`, `migrate:validate`, `migrate:rehash`), built from Tempest's statements so they compile for SQLite, MySQL and PostgreSQL,
- its authenticator (`SessionAuthenticator`, with `Lapis\Auth\User` as a Tempest model). Lapis checks every request against the database on top: a disabled account, or a password changed since the sign-in, signs the session out at once,
- its validation rules (settings, data columns and form fields check values by the same `Lapis\Validation\ValueType`),
- its `Signer` (preview links and the form token, with `SIGNING_KEY`), `PasswordHasher` (Argon2id where PHP has it), `Timelock` (every sign-in check takes 300 ms, right or wrong) and clock (`MockClock` in tests),
- its cache: one of its own for `#[Cached]` loaders and one for the page cache (`CACHE_LAPIS_LOADERS_ENABLED=false`, `CACHE_LAPIS_PAGES_ENABLED=false` turn them off),
- its HTTP client for downloads, webhooks, the spam check and IndexNow (a POST gives up after 5 seconds, a download after 30, no `allow_url_fopen` needed),
- its translator, with keys and MessageFormat 2 messages in `localization.<locale>.yml` files,
- its paginator: a data table's `->paginate()` gives Tempest's `PaginatedData`,
- Intervention Image through its Tempest integration for image variants and sharing images (GD, or Imagick with `IMAGE_DRIVER`, never any metadata), and Symfony's HTML sanitizer for rich text,
- its events: the page cache, for one, is emptied by a handler on Lapis's events, whoever made the change (the editor, scheduled publishing, a command, a plugin).
