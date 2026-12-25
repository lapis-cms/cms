---
title: Installation
description: Create a site or add Lapis to a Composer project. Start the local server and sign in as an admin.
section: Getting started
order: 20
---

# Installation

You need **PHP 8.5 or newer** and **Composer**. Choose one installation method:

- [Start a new site](#a-new-site) to get a working homepage and layout.
- [Add Lapis to an existing project](#into-an-existing-project) if you already have a Composer project.

After either method, [start the server and sign in](#https-also-locally).

## A new site

**Choose your database first.** The command below uses SQLite. For MySQL or PostgreSQL, add `--no-scripts` to the command and follow the manual setup steps below.

Run this command in the folder where you want Composer to create `my-site/`:

```bash
composer create-project lapis/app my-site
```

The starter includes a layout, a homepage, a template for pages that editors create (`[slug].php`), an error page (`_404.php`) and a configuration file.

**SQLite:** Composer runs `./lapis setup` and `./lapis skill:install` automatically. Follow the prompts to create your first admin account.

**MySQL or PostgreSQL:** If you used `--no-scripts`, finish setup manually:

1. Run `cd my-site` and copy `.env.example` to `.env`.
2. [Configure the database](deploy.md#the-database) in `.env`.
3. Run `./lapis setup` and create the first admin account.
4. If you use a coding agent, run `./lapis skill:install` to install the Lapis skill.

Setup creates `.env` and `SIGNING_KEY` if missing, prepares storage and installs vendor assets. It asks for an admin account only if there are no users and the terminal accepts input.

**No account prompt?** If setup ran without interactive input, open a terminal in `my-site/` and run `./lapis user:create`. This creates an admin by default. For an editor, use `./lapis user:create --role=editor`.

You can now [start the server](#https-also-locally).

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

For the local server above, open [the sign-in page](http://localhost:8000/_lapis/login). On another host, add `/_lapis/login` to your site's address. Sign in as an admin and check that the toolbar appears. Continue with [Your first website](first-website.md).
