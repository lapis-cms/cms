---
title: Assets and import map
description: Load JavaScript and CSS, install npm packages and update cached files without a build step.
section: Building a site
order: 60
---

# Assets and import map

Put your JavaScript and CSS in `assets/`. Lapis gives each file a versioned URL so browsers can load the latest version when you change it.

An import map tells the browser where to find JavaScript modules. Lapis downloads npm packages to `assets/vendor` and serves them from your site. You can use them without Node.js, a build step or a runtime connection to a content delivery network (CDN).

Every file gets a URL with a hash of its content, such as `/assets/css/app-3f9a1c2e.css`. Browsers may keep it for as long as they like, and a changed file gets a new URL.

## The import map

`importmap.php` names the modules and the files behind them:

```php
<?php // importmap.php
return [
    'app'      => ['path' => 'js/app.js', 'entrypoint' => true],
    'app.css'  => ['path' => 'css/app.css'],
    'htmx.org' => ['version' => '2.0.11'],      // assets/vendor/htmx.org.js
];
```

Add `<x-importmap />` to the `<head>` of your layout. It generates the import map, CSS links and `modulepreload` links for the entry point.

- To select another entry point, pass `entrypoint="admin"`.
- To load several, pass `:entrypoints="['app', 'gallery']"`.

If your `Content-Security-Policy` uses a nonce, the component adds the request's `nonce` attribute automatically. See [CSP nonces](security.md#csp-nonces).

Relative imports such as `import './nav.js'` work as they are, because the import map maps the plain URLs to the hashed ones. `url()` references in CSS get hashed URLs too. In a template, `$cms->asset('images/hero.jpg')` returns the hashed URL of a file.

## Packages from npm

Packages come from jsDelivr, with their dependencies:

```bash
./lapis importmap:require htmx.org
./lapis importmap:require swiper --css=swiper-bundle.min.css
./lapis importmap:remove htmx.org
./lapis importmap:list                        # show all import map entries
./lapis importmap:install                     # after a fresh checkout
```

Every downloaded file's hash is recorded in `importmap.php` as its `integrity`, much like a lock file. `importmap:install` refuses a download that differs from it.

## In production

In development, PHP serves the assets. For production, `./lapis assets:compile` writes them into `public/assets` with a manifest, and the web server serves them from there. `./lapis deploy` runs it for you, and `./lapis assets:clear` goes back to serving them with PHP.

## htmx

Lapis works well with [htmx](https://htmx.org). Mark a part of a template with `data-lapis-fragment`, and an htmx request that targets it gets only that part. The page renders as usual, with what its [page function](page-functions.md#answering-htmx-with-a-part) returned, and the rest of it stays on the server:

```html
<ul id="posts" data-lapis-fragment>…</ul>
<button hx-get="?offset=10" hx-target="#posts" hx-swap="outerHTML">More posts</button>
```

For anything else, `$cms->htmx('target-id')` is true when htmx sent the request for that target, so a template can answer with a fragment of its own.

Fragments never go into the page cache, and the answer gets a `Vary: HX-Request` header.

> [!TIP]
> Turn `hx-boost` off for editors in your layout, so the editor is not lost while navigating.
