---
title: Plugins
description: A plugin is a Composer package with a Plugin class. It adds settings, block types, panels, tables, pages, middleware and translations, listens to events and may bring its own editor module.
section: Extending
order: 10
---

# Plugins

A plugin is a Composer package that requires `lapis/cms` and contains a `Lapis\Plugins\Plugin` class. Install it with `composer require …`, and Lapis finds it by itself. There is nothing to register.

```bash
composer require lapis/opening-hours
./lapis plugins          # the installed plugins and what they add
```

To switch a plugin off without removing it, name it in `lapis.config.php`:

```php
// lapis.config.php
plugins: ['opening-hours' => false],
```

## The plugin class

A plugin class has a name, a title and a `register()` method. `register()` gets an `Extend` object, and every extension point is one call on it:

```php
<?php // src/OpeningHoursPlugin.php
final class OpeningHoursPlugin implements Plugin
{
    public function name(): string { return 'opening-hours'; }
    public function title(): string { return 'Opening hours'; }

    public function register(Extend $lapis): void
    {
        $lapis->settings(['hours_note' => new Text('Note')]);             // Settings panel, own group
        $lapis->blockType('hours', new BlockType(                          // <x-block type="hours" …>
            label: 'Opening hours',
            fields: new Rows('Opening hours', fields: [                    // how editors edit it: no JS
                'days' => new Text('Days'),
                'open' => new Time('Opens'),
                'closed' => new Toggle('Closed'),
            ]),
            render: fn (mixed $value, array $attributes): string => '…',  // escape it!
        ));
        $lapis->panel('opening-hours', 'Opening hours', settings: ['hours_note']); // a toolbar panel: no JS
        $lapis->pageType('event', 'Event');
        $lapis->middleware(new NoIndex(), path: 'internal/*');            // like the keys of _middleware.php
        $lapis->table('closed-days', new Table(                            // like a data/*.php file
            label: 'Closed days',
            columns: ['day' => new Date('Day', required: true)],
        ));
        $lapis->pages(__DIR__ . '/../pages', prefix: 'opening-hours');     // like the pages/ folder
    }
}
```

The plugin's settings appear in a group of their own in the Settings panel, named after the plugin (or pass `group:` to `settings()`). `BlockType` also accepts `tag:` for the default wrapper element (`'div'` by default).

A mistake in a plugin's own code, such as a block type name that is no slug or a panel name another plugin took, throws `Lapis\SiteCodeWasInvalid` when the plugin loads: a bug to fix, so it is not declared with `@throws`.

A plugin keeps its files apart, as a site does:

```
src/          the PHP classes (the PSR-4 folder)
lang/         the texts: messages.en.yml, messages.hu.yml, one file per language
components/   the view components (x-*.view.php)
pages/        routed pages (optional)
editor/       editor scripts (optional)
```

A plugin's texts are under a key of its own (`opening_hours.title`), and Lapis has Tempest discover `lang/` and `components/` like `src/`. Another language is one more file: copy `messages.en.yml` to `messages.de.yml` and translate the values. A label is then the key, `new Date('opening_hours.day')`, and it is shown in the site's language. The site's own files win over the plugin's, see [Translations](templates.md#translations).

## Editing without JavaScript

Most plugins describe how their content is edited in PHP, with the field types of [the global settings](settings.md): `Text`, `Textarea`, `Time`, `Toggle`, `Select`, `Url`, `Image`, `Color`, `Rows` and the rest. The editor draws them in its own panel, the same way on phones and in every language.

A block type's name must be free: the built-in names (`text`, `richtext`, `image`, `link` and `repeat`, the order of an `<x-repeat>`'s items) and those of other plugins are refused when the plugin loads.

### Block types with fields

When a block type has `fields`, clicking the block opens a panel with those fields. Save stores the value, and the server renders the block again with `render`. The shape of the value follows the fields:

- With `fields: new Rows(…)`, or any single field, the value is that field's value, for example a list of rows.
- With `fields: ['title' => new Text('Title'), 'urgent' => new Toggle('Urgent')]`, the value is an array with those keys.

Before a value is saved, the field types clean it. A `Time` becomes `"HH:MM"` or `null`, a `Toggle` a boolean, a `Select` one of its options, and a `Url` or an `Image` a safe address. Rows left empty are dropped, and a field left empty has no value, so the template's default shows. For rules of your own, `sanitize: fn (mixed $value): mixed` runs after that. The opening hours plugin uses it to drop rows without days or times.

> [!WARNING]
> A `Text` value is trimmed, but its HTML is kept. Escape everything `render` outputs.

### Default block values

Give a plugin block its starting value in `:default`, using the same fields or rows you would save. Put the array in the page's setup block because Tempest ends a component tag at the `>` in `=>`.

```php
<?php $map = ['address' => 'Budapest', 'provider' => 'google']; ?>
<x-block name="map" type="map" :default="$map">Map coming soon</x-block>
```

Until someone edits the block, Lapis cleans and renders the default and passes it to the fields panel or `edit(el, value)`. It stays out of storage. Removing the saved value restores the default. If the default cleans to nothing or the plugin is unavailable, the slot shows instead.

### Panels

`$lapis->panel($name, $label, settings: [...], title: …)` adds a button under "More" in the toolbar. It opens a panel that edits the listed global settings, the plugin's own or the site's, and saves them like the Settings panel does. Only admins may save settings, so only admins see the button.

## Tables and pages

A plugin's table is created, migrated and edited like a [data table](data.md) of the site, and a site file with the same name in `data/` replaces it.

The plugin's `pages/` folder is routed under the given prefix, with route files, templates with `#[Get]` loaders and page functions. When the site has its own file for the same route, the site wins. To protect the plugin's pages, add middleware for their path: `$lapis->middleware(…, path: 'opening-hours/*')`.

Tempest also discovers the components in `components/`, the console commands and the `#[EventHandler]`s of the plugin package, as in any Tempest package.

## Events

Lapis dispatches events on Tempest's event bus, from the editor, the console and your own code alike. To listen, put Tempest's `#[EventHandler]` on a method that takes the event:

```php
use Lapis\Events\BlocksPublished;
use Tempest\EventBus\EventHandler;

final class NotifyTeam
{
    #[EventHandler]
    public function onPublished(BlocksPublished $event): void
    {
        // …
    }
}
```

These events are in `Lapis\Events`:

| Event | When |
|---|---|
| `PageCreated`, `PageUpdated`, `PageDeleted` | A page record was created, changed (with the old values) or deleted. |
| `PageTrashed`, `PageRestored` | A page was moved to the trash or restored from it (`page`). |
| `PagesReordered` | Pages were put in a new order (the ids, in order). |
| `BlockSaved`, `BlocksPublished`, `DraftsDiscarded` | A block draft was saved, drafts were published or discarded. |
| `ReviewSubmitted`, `ReviewApproved`, `ReviewRejected` | Editorial review workflow events (`id`, `scope`, `pageId`, `note`, plus `submittedBy` on submission, `reviewedBy` on approval or rejection, and `published` count on approval). |
| `SettingsSaved` | The global settings were saved. |
| `MediaUploaded`, `MediaReplaced`, `MediaDeleted` | A file of the media library changed. |
| `MediaUpdated` | A file's alt text, caption or focus point changed (`changed` lists which, `movedFocus()` tells a moved focus point). |
| `DataChanged` | A record of a data table changed (`before` and `after` hold the old and new record, `null` where there is none). |
| `DataSaving` | A record is about to be created or updated (`table`, `action`, `values`, `before`). `$event->fail($message, $field)` stops the save. |
| `FormSubmitted` | A visitor sent a form. |
| `FormSubmitting` | A validated submission is about to be stored and mailed. `$event->fail($message, $field)` rejects it. |
| `UserChanged`, `SignedIn`, `SignInFailed`, `SignInLockedOut`, `SignedOut`, `PasswordResetRequested`, `PasswordResetCompleted` | An account changed, or an authentication / password reset event occurred. |
| `BackupCreated` | A backup archive was written to `storage/backups` (`path`, `name`, `size`, `createdAt`). |
| `PageRendered` | A full page was rendered. `$event->addToHeadStart($html)` inserts right after `<head>`, `$event->addToHead($html)` before `</head>` (JSON-LD, a style), `$event->addToBodyStart($html)` right after `<body>`, `$event->addToBody($html)` before `</body>` (a banner, a script), and `$html` itself can be changed. |
| `EditorStateBuilding` | The editor's data is being built. `$event->plugin($name, $data)` hands data to the plugin's editor module, which reads it with `lapis.plugin($name)`. |
| `McpRegistering` | The MCP server is assembling its tools, resources and prompts. Call `$event->tool()`, `$event->resource()` or `$event->prompt()`, see [Adding custom MCP tools](mcp.md#adding-custom-mcp-tools-plugins-and-site-code). |
| `AssetsCompiling` | `./lapis assets:compile` (and so `./lapis deploy`) is about to write `public/assets`. |
| `DoctorChecking` | `./lapis doctor` is collecting its checks. |

### Build steps and checks

The last two events are for plugins with a build step or checks of their own:

```php
#[EventHandler]
public function build(AssetsCompiling $event): void      // ./lapis assets:compile, so ./lapis deploy too
{
    if (! $this->compiler->build()) {
        $event->fail('Tailwind: the build failed');         // nothing is compiled, deploy stops
    }
}

#[EventHandler]
public function check(DoctorChecking $event): void       // ./lapis doctor (and the end of deploy)
{
    $event->check($this->built() ? 'ok' : 'warn', 'Tailwind', 'built: assets/build/app.css');
}
```

`AssetsCompiling` runs before `public/assets` is written, so the files a plugin writes into `assets/` are versioned and compiled with the rest. `DoctorChecking` takes `'ok'`, `'warn'`, `'info'` or `'fail'`, and a `'fail'` makes doctor exit with an error. `$event->production` tells whether `ENVIRONMENT` is `production`.

### Rejecting a save or a submission

`FormSubmitting` and `DataSaving` run before anything is stored, mailed or written. A handler that calls `fail()` stops it: the visitor sees the message at the `$field` (or above the form without one), and a data save throws `DataValidationFailed` (the Data API answers 422 with the messages).

```php
#[EventHandler]
public function dedupe(FormSubmitting $event): void
{
    if ($this->crm->knows($event->values['email'])) {
        $event->fail('We already have you in our list.', 'email');
    }
}

#[EventHandler]
public function guard(DataSaving $event): void       // $event->action is 'created' or 'updated'
{
    if ('products' === $event->table && ($event->values['price'] ?? 1) < 0) {
        $event->fail('The price cannot be negative.', 'price');
    }
}
```

## Outgoing webhooks

To tell another system about changes without writing a listener, list its endpoints in `lapis.config.php`:

```php
use Lapis\Webhooks\Webhook;

return new LapisConfig(
    webhooks: [
        new Webhook(
            url: 'https://hooks.example.com/lapis',
            events: ['content.published', 'data.changed', 'form.submitted'], // or ['*'] for all
            secret: env('WEBHOOK_SECRET'),                                   // optional
            maxAttempts: 5,                                                  // the default
        ),
    ],
);
```

The events are `content.published` (drafts went live), `data.changed` (a data record was created, updated or deleted, or a table reordered), `form.submitted`, `page.trashed` and `page.restored`. Each one is a JSON POST of `{"event": …, "sent_at": …, "data": {…}}` with these headers:

| Header | Value |
|---|---|
| `X-Lapis-Event` | The event, such as `content.published`. |
| `X-Lapis-Delivery` | The delivery's id. A retry sends the same id, so the receiver can drop duplicates. |
| `X-Lapis-Signature` | With a `secret`: `sha256=` and the HMAC-SHA256 of the raw body, keyed with the secret. |

Check the signature on the receiving end against the raw body, like `Webhook::verify($request, env('WEBHOOK_SECRET'), header: 'X-Lapis-Signature', prefix: 'sha256=')` does in a Lapis [page function](page-functions.md).

Deliveries are never lost to a log file. Each one is a row of the `lapis_outbox` table and is tried right after the request that caused it. An answer other than 2xx, or no answer, counts as a failed attempt and is tried again after 1 minute, then 5 minutes, 30 minutes and every 2 hours after that, by `./lapis webhooks:process`, which `schedule:run` runs every minute. After `maxAttempts` the delivery is marked failed. The webhooks of a [form](forms.md) go through the same outbox.

`./lapis webhooks:list --status=failed` shows the log, `./lapis webhooks:retry` queues every failed delivery again (or one, by id) and `./lapis webhooks:prune --days=30` deletes the old delivered and failed ones (daily with `schedule:run`). Admins have the same log at `GET /_lapis/api/webhooks?status=failed`, and `POST /_lapis/api/webhooks/{id}/retry` sends a failed delivery again at once. Neither ever shows the secret.

## Editor modules

When fields are not enough, for a map or a drag-and-drop schedule, a plugin brings its own editing interface. It is an ES module, given as `editor:` of the block type or with `$lapis->editorScript($file)`, and it is only loaded for signed-in editors. The module gets the editor's `lapis` object:

```js
export default function (lapis) {
    const { h, t } = lapis;

    lapis.registerPanel('hours', {
        label: t('opening_hours.title'),     // toolbar button
        render(body, panel) {                // panel.footer(...buttons), panel.close()
            body.append(h('p', {}, t('opening_hours.hello', { name: lapis.user.name })));
        },
    });

    lapis.registerBlockType('hours', {
        async edit(el, value) { return newValue; },   // null = cancel; the server renders it after saving
    });
}
```

A block type registered in a module wins over the `fields` of its PHP definition. The `lapis` object has these members:

| `lapis.` | |
|---|---|
| `version` | Editor API version (`1`). |
| `h(tag, attrs, ...children)` | Makes an element. |
| `t(key, params)` | A text in the site's language: a key of a `lang/messages.<locale>.yml` or `app/localization.<locale>.yml` (MessageFormat 2), or the key itself when it has none. |
| `api(path, body)` | Calls the editor API (`/_lapis/api/…`) with the editor's token. |
| `toast(text, 'error'?)` | Shows a short message. |
| `user`, `locale`, `page` | The signed-in user, the language and the page being edited (read-only). |
| `can(ability)` | Whether the user may do `'settings'`, `'users'`, `'redirects'` or `'log'` (admins only). |
| `plugin(name)` | What the plugin's PHP side added with `EditorStateBuilding::plugin()`. |
| `settings.get(key)`, `await settings.set(key, value)` | Reads a global setting. `set` saves one key or an object of `{ key: value }` pairs (admins only). |
| `registerPanel(name, def)` | Adds a toolbar panel (`label`, `render(body, panel)`, optional `title`, `meta`). |
| `registerBlockType(type, def)` | Adds a custom block editor (`async edit(el, value)`). |

## Official plugins

Thirteen official plugins are published under `lapis/*` and listed in the [plugin directory](https://lapis-cms.dev/plugins). Install any of them with `composer require`:

| Package | What it adds | MCP tools |
|---|---|---|
| `lapis/ab-test` | Cookie-based A/B testing with conversion tracking and significance | Yes |
| `lapis/agency-dashboard` | Multi-site monitoring dashboard (uptime, versions, backups, doctor) | Yes |
| `lapis/ai-assistant` | AI writing assistant for rewriting, meta descriptions and alt text | No |
| `lapis/ai-translate` | AI page translation via DeepL or OpenAI-compatible LLMs into drafts | Yes |
| `lapis/cookie-consent` | Consent banner, consent-gated scripts and a cookie list | No |
| `lapis/link-check` | Daily broken-link checker with a toolbar report | Yes |
| `lapis/map` | Map block for OpenStreetMap, Google Maps and Mapbox | No |
| `lapis/marketing` | Analytics, ad pixels, session tools and domain verifications | Yes |
| `lapis/newsletter` | Newsletter signup component and Mailchimp or Brevo sync | Yes |
| `lapis/opening-hours` | Opening hours block type, closed days table, panel and JSON-LD | No |
| `lapis/search` | Site search page and `<x-search>` component over published pages | Yes |
| `lapis/stats` | Cookie-free visitor statistics in a toolbar panel | Yes |
| `lapis/tailwind` | Tailwind CSS standalone CLI build (`./lapis tailwind:build`), no Node.js | No |

## Example and tests

To scaffold a site-local plugin or custom block type in `app/`, run the console generators:

```bash
./lapis make:plugin gallery     # app/Plugins/GalleryPlugin.php
./lapis make:block callout      # app/Blocks/CalloutBlock.php
```

[lapis/opening-hours](https://github.com/lapis-cms/opening-hours-plugin) is a complete plugin with its own tests, and it uses almost every extension point (all but pages). It is a good start for your own plugin: copy it, then rename the package, the namespace and `name()`.

```bash
composer require lapis/opening-hours
```

For tests, `Lapis\Testing\LapisTestCase` has `assertPluginLoaded()`, `renderBlock()` and `editorState()`. To catch events, use Tempest's `$this->eventBus`. See [Testing](testing.md).
