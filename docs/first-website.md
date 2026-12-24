---
title: Your first website
description: Build a homepage and an opening hours page for Crumb Bakery with the starter layout and your own CSS.
section: Getting started
order: 30
---

# Your first website

Crumb Bakery needs two things on its homepage: a photo of the bread and a way to find out when the shop opens. Start with the running [starter site](installation.md) and a photo of your own.

## Build the homepage

Save your photo as `assets/images/bread.jpg`. Create the `images` folder if needed. Replace `pages/index.php` with:

```html
<x-layout>
    <section class="hero">
        <h1>Bread that had time to grow</h1>
        <img :src="$cms->asset('images/bread.jpg')" alt="Fresh loaves" class="hero-photo">
    </section>
    <p><a href="/hours">When is the bakery open?</a></p>
</x-layout>
```

The starter's `components/x-layout.view.php` supplies the header, navigation and footer. It puts the content between the two layout tags where `<x-slot />` appears. `$cms->asset()` gives the browser a versioned URL for the photo.

Add this rule to `assets/css/app.css` and refresh `/`. The image should fit even when you narrow the window.

```css
.hero-photo {
    display: block;
    max-width: 100%;
    height: auto;
}
```

## Give the link a destination

Create `pages/hours.php`:

```html
<x-layout title="Opening hours">
    <h1>Opening hours</h1>
    <x-block name="hours" tag="p">Tuesday to Saturday, 7 am to 2 pm</x-block>
    <a href="/">Back to the bakery</a>
</x-layout>
```

Follow the homepage link. The filename gives you `/hours` without registering a route. Sign in at `/_lapis/login` and return to `/hours`. Click the opening times and change Saturday's hours. The heading stays fixed because only the paragraph is a block.

## Check what visitors see

Open `/hours` in a private window. The original hours should still be there. In the signed-in window, open **Drafts**, check the change and click **Publish**. Refresh the private window to see the new hours.

As an admin, open **Settings** and change **Site name** to **Crumb Bakery**. The starter uses that setting in the header on both pages.

Next, use [image and text blocks](blocks.md) for the homepage, then [hand the site over to the bakery](client-handover.md).
