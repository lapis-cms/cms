---
title: Recipes
description: Follow examples for blogs, contact forms, price lists, translations, galleries and moving a site to a new host.
section: Building a site
order: 90
---

# Recipes

These examples use the [starter site](installation.md) and a bakery called Crumb. All paths start at the project root.

## Start a blog

Create `pages/blog/index.php` to list the newest posts first:

```php
<?php
$posts = $cms->pages(under: 'blog', order: 'newest');
?>
<x-layout>
    <h1>From the bakery</h1>
    <ul>
        <li :foreach="$posts as $post">
            <a :href="$post->url()">{{ $post->title }}</a>
        </li>
    </ul>
</x-layout>
```

Give each post the same [template](templates.md) in `pages/blog/[slug].php`:

```html
<x-layout>
    <article>
        <h1>{{ $page->title }}</h1>
        <x-block name="body" type="richtext"><p>Start writing here.</p></x-block>
    </article>
</x-layout>
```

In **Pages → New page**, create “Our first loaf” at `/blog/our-first-loaf`. Write the post and publish it. Visit `/blog` to follow the link. Each [dynamic route](routing.md) needs a saved page.

## Add a contact form

Create `forms/contact.php`:

```php
<?php
use Lapis\Forms\Form;
use Lapis\Forms\Fields\{Email, Textarea};

return new Form(
    title: 'Contact',
    fields: [
        'email' => new Email('Your email', required: true),
        'message' => new Textarea('How can we help?', required: true, max: 2000),
    ],
    submit: 'Send',
);
```

Render it in `pages/contact.php`:

```html
<x-layout>
    <h1>Contact Crumb</h1>
    <x-form name="contact" />
</x-layout>
```

Send a message at `/contact` and check **Submissions**. To receive email too, [configure mail](email.md) and add `notify: ['hello@example.com'],` after `submit`, using your own address. See [Forms](forms.md) for spam protection and retention.

## Make an editable price list

Create `pages/prices.php`. The keys in each starter row match the block names:

```php
<?php
$prices = [
    ['bread' => 'Country loaf', 'price' => '€5'],
    ['bread' => 'Seeded rye', 'price' => '€6'],
];
?>
<x-layout>
    <h1>Today’s bread</h1>
    <x-repeat name="prices" tag="ul" item-tag="li" :items="$prices">
        <x-block name="bread" tag="strong">New loaf</x-block>
        <x-block name="price" tag="span">€0</x-block>
    </x-repeat>
</x-layout>
```

At `/prices`, turn on editing, duplicate a row, change the name and price, then publish. Once you edit the [repeatable list](blocks.md#repeatable-lists), its saved rows replace the defaults.

## Add a second language

Keep `locale: 'en',` in `lapis.config.php` and add this argument just below it:

```php
locales: ['en' => 'English', 'hu' => 'Magyar'],
```

Add a language switcher beside the main menu in `components/x-layout.view.php`:

```html
<nav aria-label="Language">
    <a :foreach="$cms->alternates() as $alt" :href="$alt['url']" :hreflang="$alt['locale']">
        {{ $alt['name'] }}
    </a>
</nav>
```

Edit and publish the home page separately at `/` and `/hu`. The switcher links to each language’s home page by default. To pair individual pages, enable `linkTranslations: true,` and [link their translations](multilingual.md).

## Build a portfolio gallery

For a gallery of custom cakes, create `pages/portfolio.php`:

```html
<x-layout>
    <h1>Celebration cakes</h1>
    <x-repeat name="cakes" class="gallery" item-tag="figure">
        <x-block name="photo" type="image" />
        <x-block name="caption" tag="figcaption">Cake name</x-block>
    </x-repeat>
</x-layout>
```

At `/portfolio`, add an item and click the image placeholder to choose a photo from the [media library](images.md). Add alt text and a caption. Drag the best shot to the top and publish.

## Move production to a new host

Install the same site code and `composer.lock` on the [new host](deploy.md). Point the web root at `public/` and prepare persistent, writable `storage/`. **Transfer the production `SIGNING_KEY` separately and securely.** The backup contains the database and uploads only. Keep the production key out of staging.

On the old host, pause cron and stop writes before taking the final backup:

```bash
./lapis down
./lapis backup --name=move
./lapis backup:list
```

Keep an offsite copy. Before running the restore commands on the new host:

1. Transfer the archive to `storage/backups/`.
2. Set the original `SIGNING_KEY`, `ENVIRONMENT=production` and the live `BASE_URI` in `.env`.
3. Configure the destination database in `.env`. Check that it is empty.

```bash
composer install --no-dev --optimize-autoloader
./lapis backup:list
./lapis backup:restore move
./lapis deploy
./lapis doctor
```

Check the home page, uploads and editor over HTTPS before switching DNS. Run `schedule:run` every minute on the new host only. Verify [daily and offsite backups](deploy.md#backups) before retiring the old host.

## Bring existing HTML and CSS

Copy your stylesheet into `assets/css/app.css`. The starter’s `<x-importmap />` already loads it. Keep shared headers and footers in `components/x-layout.view.php` and put the page content in `pages/about.php`:

```html
<x-layout>
    <section class="hero">
        <x-block name="headline" tag="h1" class="hero-title">Meet Crumb</x-block>
        <p>We bake by the river every morning.</p>
    </section>
</x-layout>
```

At `/about`, the heading still matches `.hero-title` and editors can change it. Convert other elements to [blocks](blocks.md) as needed. Keep relative paths to fonts and images intact when copying [assets](assets.md).
