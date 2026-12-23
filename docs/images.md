---
title: Images and media
description: Images are uploaded once and shown everywhere in the size the place needs, with retina variants, WebP and a focus point. The media library keeps every file.
section: Building a site
order: 40
---

# Images and media

In Lapis, an image is uploaded once and shown everywhere in the size the place needs. The template sets the size, and Lapis makes a variant of the image for it: in 1x and 2x, in WebP when the server can, with `srcset`, `width`, `height` and `loading="lazy"`. Editors never resize an image by hand.

## The place sets the size

The `size` attribute of an image block tells Lapis how large the image is on the page:

```html
<x-block type="image" name="portrait" size="440x528" />          <!-- cropped around the focus point -->
<x-block type="image" name="cover" size="1200" />                <!-- width only, ratio kept -->
<x-block type="image" name="logo" size="x80" fit="contain" />
<x-block type="image" name="card" size="card" />                 <!-- a named size -->
```

With a width and a height, the image is cropped around its focus point. With only a width (`1200`) or only a height (`x80`), the ratio is kept. `fit="contain"` fits the whole image into the box instead of cropping it.

### Named sizes and limits

When several places use the same size, give it a name in `lapis.config.php`:

```php
// lapis.config.php
new LapisConfig(
    imageSizes: ['card' => new ImageSize(300, 200, fit: 'cover', quality: 80)],   // Lapis\Media\ImageSize
    imageMaxWidth: 2000,          // upper limit for images without a size
    uploadMaxDimension: 6000,     // larger originals are scaled down once on upload (0 = never)
    maxUploadMb: 16,              // max upload size in megabytes
    uploadExtensions: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'pdf'],
);
```

### From a template

Outside a block, for example for an image from a [data table](data.md), ask for a variant yourself:

```php
$image = $cms->imageVariant($url, '800x450');   // ['src', 'srcset', 'width', 'height']
```

## Crop and rotate one place

An editor can turn and cut an image for one place without touching the upload. Click the image, then **Crop & rotate** in the image dialog:

- **Rotate 90° left** and **Rotate 90° right** turn the preview at once.
- The crop box moves by dragging and resizes by its corner and edge handles. With the box focused, the arrow keys move it and Shift with the arrow keys resizes it.
- **Free**, **16:9**, **4:3** and **1:1** set the box's ratio. When the template gives the place a width and a height (`size="440x528"`), the ratio is fixed to it.
- **Reset** brings back the whole upright image, and **Apply** saves the change as a draft. Undo and redo work as for any other change.

The block's value keeps the change next to `src` and `alt`:

```json
{ "src": "/uploads/2026/12/photo.jpg", "alt": "Our team", "rotate": 90, "crop": { "x": 0.1, "y": 0.2, "w": 0.6, "h": 0.5 } }
```

`rotate` is clockwise, `90`, `180` or `270`. `crop` is a share of the turned image: `x` and `y` from the top left corner, `w` and `h` its size, each side at least `0.05`. The server cleans what it gets: other angles become `0`, a crop is clamped into the image, and the whole image (`0, 0, 1, 1`) is the same as no crop. Values without `rotate` and `crop` show as before.

Lapis turns the image first, cuts the crop, and then makes the variant for the place, so `width` and `height` are those of the result. Each place gets its own variant file (its name holds the turn and the crop, like `-r90-c100-200-600-500`), and the same upload can show differently in two places. SVGs are shown whole and upright.

From a template, pass the same values to `imageVariant()`:

```php
$image = $cms->imageVariant($url, '800x450', rotate: 90, crop: ['x' => 0.1, 'y' => 0.2, 'w' => 0.6, 'h' => 0.5]);
```

## How variants work

The original file is always kept, and the page always gets a variant made for the place. When the original is smaller than the place, nothing is upscaled: the variant stays smaller, and no 2x is made.

Images without a size are encoded again too, so no EXIF or GPS data leaks from a phone photo. SVGs and the images under `/assets` stay unchanged.

Variants are files under `storage/uploads/_variants`, made the first time a page shows them. When the template's size or the image's focus point changes, a new variant is made. `./lapis media:prune` removes the old ones. Variants of an old crop or turn stay until `./lapis media:regenerate`.

Images go through [Intervention Image](https://image.intervention.io), with GD by default. With `IMAGE_DRIVER=Intervention\Image\Drivers\Imagick\Driver` in `.env`, Imagick does the work (its memory is outside PHP's `memory_limit`). What Lapis writes never has metadata (a phone photo's GPS position is dropped).

### Memory

GD decodes the whole image into memory, about 4.2 bytes per pixel. Before processing an image, Lapis checks that it fits in `memory_limit`. When it does not, the upload fails with a clear message, and pages show the original instead of a variant, because PHP's out-of-memory error cannot be caught.

A `memory_limit` of 128M is enough for photos of about 25 megapixels, 256M for about 57. `./lapis doctor` prints the limit of the server.

## Media library

The media library (toolbar → Media library) holds every uploaded file:

- **Finding files:** search by name and alt text, and filter by type. Drop files on it to upload them.
- **Per file:** the dimensions, the file size, the date, the alt text and a caption. When an image is picked for a block, Lapis offers its alt text.
- **Focus point:** mark the most important part of an image, and every crop follows it.
- **Where it is used:** the pages and blocks that show the file, drafts too, with links.
- **Replace:** a new file in place of the old one, everywhere it is used.
- **Delete:** when the file is in use, the library shows where first.
- **Unused filter:** the **Unused** chip beside the search shows only files that no page, setting or data record shows, with their number in the chip. Trashed pages do not count as a use. The library list (`GET /_lapis/api/media`) returns `usage_count` and `used` for every file and `unused_count` for the library. Add `?unused=1` to list only the unused ones.
- **Bulk delete:** **Select** shows a checkbox on every file, with **Select all visible**, **Clear selection** and **Delete selected**. When the selection holds files in use, a dialog says how many are in use and how many are not. The editor then deletes only the unused ones, deletes all of them anyway, or cancels. A toast reports how many files were deleted. Each deleted file is written to the Log panel, and its variants are removed.

Scripts can delete several files with `POST /_lapis/api/media/bulk-delete` and a body like `{"paths": ["2026/12/a-1b2c3d.jpg"], "force": false}`. The paths are the `path` values of the list. Without `force`, files in use stay, and the answer names them under `skipped` with the places that use them. Paths that are not in the library are skipped as `not_found`, and a path with `..` or a leading slash refuses the whole request. Like every editor write it needs a signed-in editor and the `X-Lapis-Token` header.

From the console, `./lapis media:stats` shows the storage used and the number of unused files, `./lapis media:prune [--orphans]` removes stale variants, `./lapis media:regenerate` deletes every variant so that pages make them again, and `./lapis media:clean-svg [--dry-run]` runs every uploaded SVG through the current sanitizer again (`--dry-run` lists files that would change without modifying them).
