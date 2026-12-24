---
title: Installation
description: Create a new Lapis site from the starter, or add Lapis to an existing Composer project. Either way, one setup command prepares the site.
section: Getting started
order: 20
---

# Installation

Lapis needs PHP 8.5 or newer and Composer. The quickest way to start is the starter site, which gives you a working site with a layout and a home page. You may also add Lapis to a project you already have.

## A new site

The starter site, `lapis/app`, is a project of its own. It comes with a layout, a home page, a `[slug].php` template for the pages editors create, a `_404.php` page and a config file:

```bash
composer create-project lapis/app my-site
```

Composer runs `./lapis setup` and `./lapis skill:install`. Setup creates `.env` and a `SIGNING_KEY` if missing, prepares storage, installs vendor assets and prompts for the first **admin** account if there are no users. In a noninteractive shell, setup skips the prompt. Run `./lapis user:create` later in a terminal. It defaults to `admin` too. Use `./lapis user:create --role=editor` for an editor.

The starter uses SQLite. To start with MySQL or PostgreSQL, add `--no-scripts` to `composer create-project`, enter `my-site/`, copy `.env.example` to `.env` and [configure the database](deploy.md#the-database) **before** running `./lapis setup`. Run `./lapis skill:install` separately if you want the coding agent skill.

## Into an existing project

`composer require` installs the library in `vendor/`. Your project supplies the console, web entry point and site files. From the project root, require the same versions as the [lapis/app starter](https://github.com/lapis-cms/app), including its explicit Tempest constraint:

```bash
composer require 'lapis/cms:^1.3.1' 'tempest/framework:^3.21@dev'
```

Create the following files only if the paths are free. If you already have a console or front controller, keep it and integrate the Lapis calls into your existing dispatch logic, or use a separate starter project. The examples assume the standard Composer `vendor/` directory and a web server rooted at `public/`.

**`lapis`** in the project root:

```php
#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

Lapis\Lapis::console(__DIR__)->run();
```

**`public/index.php`**:

```php
<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

Lapis\Lapis::web(dirname(__DIR__))->run();
```

For a working home page, copy the matching site files together. These commands download a reference copy beside your project and skip existing files:

```bash
composer create-project --no-install --no-scripts lapis/app ../lapis-starter
cp -Rn ../lapis-starter/{app,assets,components,pages,importmap.php,lapis.config.php} .
chmod +x lapis
```

Merge any skipped files by hand. `pages/index.php` uses `components/x-layout.view.php`, which reads settings from `lapis.config.php` and loads assets through `importmap.php`. For classes in `app/`, merge the starter's `"App\\": "app/"` mapping into `autoload.psr-4` in `composer.json` and run `composer dump-autoload`.

Choose a dedicated database. SQLite uses `storage/content/lapis.sqlite` by default. For MySQL or PostgreSQL, [set the connection in `.env`](deploy.md#the-database) first so the tables and first admin account go into the intended database. Then run setup from the project root:

```bash
./lapis setup
```

## HTTPS, also locally

Editing needs a secure origin. Browsers only send the `Sec-Fetch-Site` header on secure origins, and Tempest's CSRF protection refuses every POST without it.

For a quick try, PHP's built-in server on `localhost` works over plain HTTP because browsers treat `localhost` and `127.0.0.1` as secure origins:

```bash
# Run from the project root (cd my-site for a new starter site)
php -S localhost:8000 -t public/
```

Any other local domain (such as `*.test`) and every live server needs HTTPS.

Once the site is running on a secure origin, sign in at `/_lapis/login` with your admin account. Continue with [Your first website](first-website.md).
