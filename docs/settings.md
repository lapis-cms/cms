---
title: Global settings
description: Global settings are the values that are the same on every page, such as the site's name or the menu. They are declared in lapis.config.php and edited in the toolbar.
section: Building a site
order: 50
---

# Global settings

Global settings are the values that are the same on every page: the site's name, the menu, a phone number, an accent colour. You declare them in `lapis.config.php`, and admins edit them in the toolbar, under Settings.

## Declaring them

Each setting is a field with a label, and the field's type decides how it is edited:

```php
<?php // lapis.config.php
use Lapis\LapisConfig;
use Lapis\Settings\Fields\{Color, Image, Menu, Rows, Select, Text, Toggle, Url};

return new LapisConfig(
    locale: 'en',
    settings: [
        'site_name' => new Text('Site name', default: 'Lapis'),
        'menu' => new Menu('Main menu', default: [['label' => 'Home', 'url' => '/']]),
        'accent' => new Color('Accent color', default: '#c2410c'),
        'og_image' => new Image('Sharing image'),
        'theme' => new Select('Theme', ['light' => 'Light', 'dark' => 'Dark']),
        'newsletter' => new Toggle('Newsletter box', default: true),
        'social' => new Rows('Social links', fields: ['label' => new Text('Name'), 'url' => new Url('URL')]),
        'phone' => new Text('Phone', group: 'Contact details'),
    ],
    pageTypes: ['page' => 'Page', 'post' => 'Blog post'],
);
```

These field types are available in `Lapis\Settings\Fields`:

| Field | Value |
|---|---|
| `Text`, `Textarea` | text |
| `Email`, `Url` | an e-mail address, a safe address |
| `Color` | a colour |
| `Image` | an image from the media library |
| `Time` | `"HH:MM"` |
| `Toggle` | `true` or `false` |
| `Select` | one of its options |
| `Rows` | repeatable rows of sub fields, each of its own type |
| `Menu` | a list of menu items |

The `group:` argument puts a setting into a group of the Settings panel. On [multilingual sites](multilingual.md#translatable-settings), pass `translatable: true` to store a separate value per content language (falling back to the default language when empty, and on `Rows`, set it on the `Rows` field itself rather than its sub-fields). Plugins use the same field types to describe how their blocks are edited, see [Plugins](plugins.md).

## In templates

Every template has the settings in `$site`:

```html
<title>{{ $site->site_name }}</title>
<a :foreach="$site->get('social', []) as $link" :href="$link['url']">{{ $link['label'] }}</a>
```

`$site->get()` takes a default for a setting that is not filled in. In PHP code, use `Lapis\setting('phone')`. A `Menu` setting is what `$cms->menu()` falls back to while no page is marked "Show in the menu".

## Name clashes

Settings fields, data table columns and form fields share some class names, such as `Text` and `Email`, in different namespaces. In a file that needs two of them, give one an alias:

```php
use Lapis\Data\Columns\Text as TextColumn;
```

## All options in `lapis.config.php`

Every argument of `LapisConfig` is optional and has a default:

| Option | Default | What it sets |
|---|---|---|
| `locale` | `'en'` | Language of `<html lang>`, `og:locale` and the editor ([Translations](templates.md#translations)) |
| `locales` | `[]` | Content languages as `code => name`. More than one enables multilingual mode ([Multilingual sites](multilingual.md)) |
| `prefixDefaultLocale` | `false` | Prefix the default language's URLs too (`/en/about`), with `Accept-Language` redirect on `/` ([Multilingual sites](multilingual.md#enabling-it-in-lapisconfigphp)) |
| `editorLocale` | `null` | Language of the editor UI, independent of content language. `null` uses `locale` ([Multilingual sites](multilingual.md#enabling-it-in-lapisconfigphp)) |
| `linkTranslations` | `false` | Match individual pages across languages (translation groups, per-page `hreflang`, and editor link/unlink UI). When `false`, switching languages goes to the target language's home page ([Multilingual sites](multilingual.md#linking-translations-optional)) |
| `settings` | `[]` | Global settings shown in the Settings panel |
| `pageTypes` | `['page' => 'Page']` | Page types offered when creating a page ([Routing](routing.md#page-types)) |
| `pageCache` | `null` | Full page cache for guests: `null` enables it in production only |
| `sessionDays` | `14` | Session lifetime in days for signed-in editors |
| `twoFactorIssuer` | `null` | The name authenticator apps list two-factor accounts under. `null` uses the `site_name` setting, else "Lapis" ([Security](security.md#two-factor-sign-in)) |
| `maxUploadMb` | `16` | Maximum upload size in megabytes ([Images](images.md#named-sizes-and-limits)) |
| `uploadExtensions` | `['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'pdf']` | Allowed file extensions for uploads |
| `imageSizes` | `[]` | Named `ImageSize` definitions for `<x-block type="image">` ([Images](images.md#named-sizes-and-limits)) |
| `imageMaxWidth` | `2000` | Maximum width in pixels for images without a `size` |
| `uploadMaxDimension` | `6000` | Scales larger originals down on upload (`0` disables it) |
| `plugins` | `[]` | Switch installed plugins off by name (`['opening-hours' => false]`, [Plugins](plugins.md)) |
| `editorAllowedIps` | `EDITOR_ALLOWED_IPS` or all | IPv4/IPv6 addresses and CIDR ranges allowed to use `/_lapis/*` ([Security](security.md#restricting-the-editor-by-ip)) |
| `trustedProxies` | `null` | Reverse proxies whose `X-Forwarded-For` and `X-Forwarded-Proto` headers are trusted (`?array`, `null` reads `TRUSTED_PROXIES`, [Deploying](deploy.md#behind-a-proxy)) |
| `editorHelp` | `null` | Markdown file (relative to the site root) shown at the top of the Help panel (`?string`, `null` uses `help.md` if present, [The editor and users](editor.md#help-for-editors)) |
| `backupKeep` | `14` | Number of automatic backups kept ([Deploying](deploy.md#backups)) |
| `backupOffsite` | `null` | Where backups are uploaded too: `S3Target::fromEnv()` or `SftpTarget::fromEnv()` ([Deploying](deploy.md#offsite-backups)) |
| `auditLogDays` | `365` | Days audit log entries are kept ([The editor and users](editor.md#the-audit-log)) |
| `schema` | `new SchemaOrg()` | Home page JSON-LD type and property mapping ([SEO](seo.md#structured-data)) |
| `articleTypes` | `['post']` | Page types emitted as `BlogPosting` and `og:type` article ([SEO](seo.md#structured-data)) |
| `robots` | `[]` | Extra lines for `/robots.txt` in production ([SEO](seo.md#addresses-sitemap-robots)) |
| `ogImage` | `new OgImageStyle()` | Automatic sharing image colours, or `false` to disable ([SEO](seo.md#sharing-image)) |
| `indexNow` | `true` | Ping search engines on publish in production ([SEO](seo.md#indexnow)) |
| `captcha` | `null` | Captcha provider for forms ([Forms](forms.md#spam-protection)) |
| `errorNotifications` | `null` | Error and failed backup alerts (`ErrorNotifications`, `null` reads `.env`, `false` disables them, [Deploying](deploy.md#error-notifications)) |
| `notifyNewSignInIp` | `true` | Send a security alert e-mail on sign-in from an unseen IP address when e-mail is configured ([Security](security.md#signing-in)) |
| `requireApproval` | `false` | Require an admin to approve editor drafts before they go live ([The editor and users](editor.md#editorial-approval-workflow)) |
| `webhooks` | `[]` | Outgoing webhook endpoints (`list<Lapis\Webhooks\Webhook>`, [Plugins](plugins.md#outgoing-webhooks)) |
| `mcp` | `false` | Remote Streamable HTTP MCP endpoint at `/_lapis/mcp`: `false`, `true`, or `'read-only'` (`bool\|string`, [MCP server](mcp.md)) |
