# Changelog

All notable changes to Lapis. The project follows [semantic versioning](https://semver.org): from 1.0 on, what [the API review](docs/api-review.md) lists as public only changes in compatible ways within a major version.

## 1.4.0 – 2026-12-24

- A plugin's block takes its starting value in `:default`: it shows on the page, and the editor's fields open with it.
- `<x-form>` takes fields and a button of your own between its tags. Lapis adds the spam protection, puts back what the visitor typed after an error, and shows the errors after the inputs.
- `<x-repeat>` puts no white space at the start and the end of an item, which showed as a gap after an icon.

## 1.3.5 – 2026-12-24

- Fix a space showing before punctuation after a link or formatted text in a block's default content (`<a>link</a>.`), and after a block inside a sentence.
- Fix an invalid import map (`"imports": []`) on sites without scripts, which the browser reported as an error.
- Fix `Ctrl+Shift+S` doing nothing right after typing: it now saves the text first, then publishes it.
- Fix pages failing with a 500 for a visitor who opens them while `cache:clear` or `deploy` empties the cache.

## 1.3.4 – 2026-12-24

- Fix `cache:clear`, and with it `deploy`, failing with "directory not empty" when a visitor's request writes to the cache at the same time. Emptying the page cache after a change in the editor is safe the same way.
- Fix `schedule:run` failing on every run once Tempest's record of the last runs was damaged (a full disk, a killed process). Lapis removes the damaged file, and the due tasks run again.

## 1.3.3 – 2026-12-24

- Fix `<x-form>` rendering an empty form on installed sites: Tempest's component of the same name took precedence over Lapis's. A site's own `components/x-form.view.php` still wins.
- Guard destructive MySQL and PostgreSQL resets in `LapisTestCase` and use the same database configuration for resets and migrations.
- Add a first website tutorial, a client handover guide, seven recipes and editor screenshots. Clarify installation, deployment and backup recovery.

**Upgrade for server database tests:** Set `ENVIRONMENT=testing` and use a disposable `DB_DATABASE` ending in `_test` or `_testing`. Confirm its exact name in the `<php>` section of `phpunit.xml`, for example `<const name="LAPIS_TEST_DATABASE" value="bakery_test"/>`. Use a separate test server and credentials. See [Server databases](https://github.com/lapis-cms/cms/blob/v1.3.3/docs/testing.md#server-databases). SQLite tests need no changes.

## 1.3.2 – 2026-12-23

- Bring all documentation files, `README.md` and the coding-agent skill (`SKILL.md`) up to date with v1.3: document the `/up` health check endpoint, all remaining `LapisConfig` options (`trustedProxies`, `editorHelp`, `webhooks`, `mcp`), MCP CLI commands and custom MCP APIs, the Account panel's Connected AI assistants UI, all 7 missing `Lapis\Events\*` classes, `PageRendered` head/body-start hooks, the 13 official plugins, missing `$cms` and `$page` methods, `<x-sections>`, form conversion hooks, `Records` CSV helpers, `PageBuilder`/`ApiClient` test helpers and the updated proxy guide in `security.md`.

## 1.3.1 – 2026-12-23

- Write signing keys to private files and reject incomplete atomic writes.
- Raise the minimum Guzzle, PSR-7 and HTML Sanitizer versions, exclude vulnerable PHP Generator releases and update Playwright.
- Load breadcrumb ancestors in batches for deeply nested pages.
- Run weekly dependency audits, pin GitHub Actions and verify Packagist update requests after automatic and manual releases.

**Upgrade:** Until Tempest publishes a stable release with the dependency fix, add `"tempest/framework": "^3.21@dev"` to your root Composer requirements and keep `prefer-stable` enabled. Run `composer update lapis/cms tempest/framework --with-all-dependencies` and `composer audit`.

## 1.3.0 – 2026-12-22

### Model Context Protocol (MCP)
- Built-in Model Context Protocol (MCP) server (`2025-03-26` / `2024-11-05`) with zero external dependencies, supporting both local stdio (`./lapis mcp [--read-only]`, `./lapis mcp:config [--remote] [--write]`, `./lapis mcp:key`, `./lapis mcp:revoke <email>`) and opt-in online Streamable HTTP (`POST /_lapis/mcp`, configured via `mcp: true | 'read-only'` in `lapis.config.php`).
- Full **OAuth 2.1 + PKCE (`S256`) + Dynamic Client Registration** (`/.well-known/oauth-protected-resource`, `/.well-known/oauth-authorization-server`, `/_lapis/oauth/*`) so non-technical clients connect Claude.ai, ChatGPT, or Claude Desktop using their own Lapis account (including 2FA, role-scoped permissions, `requireApproval` enforcement, real `user_id` attribution in Audit Log, and a "Connected AI assistants" section in the editor's Account panel with one-click disconnect and personal Bearer keys; schema step 19), alongside optional static `.env` keys (`LAPIS_MCP_KEY` / `LAPIS_MCP_READ_KEY`).
- 30 draft-first built-in tools, 6 `lapis://site/*` resources, 3 guided prompts, and the `Lapis\Events\McpRegistering` event so plugins and site code can register custom tools, resources, and prompts. See [MCP](docs/mcp.md).

## 1.2.0 – 2026-12-22

### Multilingual sites
- Locale-aware pages, URL prefixes, `LocaleContext`, `Cms::alternates()`, localized global scopes and settings, hreflang tags, multilingual sitemap, full-URL redirects, and localized forms (`LapisConfig::$locales`, `linkTranslations`).
- Editor language switcher, translation modal, duplicate-to-locale (linked or unlinked), and stale-translation indicators in the toolbar, Pages panel, and API (`PagesApiController`) when the source language has newer changes.

### Editor & workflow
- Page sections: `<x-sections name="body" :allow="[…]" :max="…" :default="[…]" />` lets editors build pages from section view components (`components/sections/x-{type}.view.php`, with `$section = new Lapis\Sections\Section(…)` metadata). Being regular components, they also work standalone anywhere (`<x-hero />`).
- Editorial approval workflow: opt-in `requireApproval: true` in `lapis.config.php` lets editors submit drafts for admin review with review notes, e-mail notifications, and approve/reject actions in the toolbar (schema step 17).
- Page Trash with soft-delete, restore, permanent purge, and automatic retention cleanup.
- Scheduled unpublish (page expiration) with editor date/time picker and cron/no-cron runner (schema step 15).
- Visual revision diff comparing history versions side by side and inline.
- Page-wide undo/redo with toolbar controls, keyboard shortcuts, and list/section restoration.
- Concurrent editing awareness with edit locks and save-conflict warnings.
- Page content search inside the Pages panel across titles and published/draft blocks with highlighted snippets.
- Responsive preview switcher (desktop, tablet, mobile) directly in the toolbar.
- Rich-text internal page picker for inserting links without typing URLs.
- Editor Help panel, `?` keyboard shortcut overlay, first-login onboarding tip, and per-block `help=` hints.

### Media
- Per-placement image crop and rotation (`Placement`, `Variants`) with an interactive crop/rotate modal in the editor.
- Media library bulk delete and unused-orphans filter.

### Data & forms
- Data table `Reference` column type with `->with()` eager loading and an editor record picker.
- New data column types: `MultiSelect`, `Tags`, `Gallery`, and `File`.
- Data panel search, column filtering, sorting, and CSV import/export.
- Visual Form Builder in the editor storing custom forms in the database alongside file-defined forms, integrated with `FormRegistry` (schema step 18).
- Conditional form fields (`showWhen`) and multi-step forms with progress indicators.
- Private `File` upload form field with MIME/size validation, e-mail attachments, and scheduled pruning.
- GDPR submission tools: search by e-mail, JSON/CSV export, and audited erasure.
- Reliable webhooks outbox (`lapis_outbox`, schema step 16) with exponential retry backoff, HMAC signing, delivery log API, and `./lapis webhooks:list` / `webhooks:retry` CLI.

### SEO, feeds & caching
- Tagged selective page cache invalidation (`PageCacheRules::tag()`, `$cms->cacheTag()`, `PageCache::invalidateTag()`).
- Accessibility checks and WCAG contrast analyzer integrated into page SEO checks.
- RSS 2.0 and Atom feed helpers (`Feed::rss()`, `Feed::atom()`).

### Security & authentication
- Two-factor sign-in (TOTP, RFC 6238) with recovery codes, server-generated QR code, Account panel setup, admin reset, and `./lapis user:reset-2fa <email>` (schema step 14). `Auth::attempt()` returns `false` until the 2FA challenge completes (`Auth::challenge()`, `Auth::completeChallenge()`).
- Session invalidation ("Log out everywhere") across devices.
- Optional editor IP allowlist (`editorAllowedIps`).
- Per-request CSP nonce helper (`$cms->nonce()`, `SecurityHeaders`).
- Trusted proxy support (`trustedProxies`) for accurate client IP rate-limiting and `X-Forwarded-Proto`.
- Auth security audit events with new sign-in IP alerts, plus audit log CSV/JSON export.

### Operations & DX
- `/up` health check endpoint with API-key-gated diagnostics (PHP/Lapis version, DB, backups, doctor checks).
- Offsite backups (`backupOffsite` in `lapis.config.php`) to S3-compatible storage (`S3Target`, SigV4, no SDK) or SFTP (`SftpTarget`), `./lapis backup:push`, `OffsiteTarget` interface, and `BackupCreated` event.
- Remote content pull (`./lapis pull`) and API-key-protected backup download endpoint.
- Static HTML site export (`./lapis export [--output=dist] [--base-url=…] [--clean]`).
- Error notifications for uncaught production exceptions.
- Package update checks in `./lapis doctor` (`UpdateChecker`).
- Scaffolding commands (`./lapis make:page`, `make:block`, `make:table`, `make:form`, `make:plugin`).
- Lifecycle events (`PageCreated`, `PageUpdated`, `PageDeleted`, `BlocksPublished`, `BackupCreated`, etc.) and expanded `LapisTestCase` test helpers.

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
