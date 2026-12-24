---
title: Testing
description: Test your site with LapisTestCase on temporary storage, and run Lapis's own unit, integration and browser tests inside the package.
section: Running a site
order: 60
---

# Testing

This page covers two kinds of tests. Your site's own tests use `LapisTestCase`, which boots the site on temporary storage. Lapis's own tests run inside the package, on a fixture site of their own.

## Testing your site

A site built on Lapis can use `Lapis\Testing\LapisTestCase` for its tests. Each test gets temporary storage and, with SQLite, a fresh database file. Set `DB_CONNECTION` to `sqlite` in your test configuration for the simplest setup.

> [!WARNING]
> **Use a disposable database for server tests.** Before each test Lapis disconnects other sessions and recreates the MySQL database or the PostgreSQL `public` schema. Use a separate test server and credentials that have no access to live data. Read [Server databases](#server-databases) before running tests with MySQL or PostgreSQL.

These examples assume your site has a blog post template and an about page with the blocks shown:

```php
use Lapis\Testing\LapisTestCase;

final class BlogTest extends LapisTestCase
{
    public function test_a_post_shows_its_body(): void
    {
        $this->page('blog/first', 'First', type: 'post')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Hello</p>']]);

        $this->assertRouteResolves('blog/first', 'blog/[slug].post.php');
        $this->assertSeeText($this->visit('/blog/first')->assertOk(), 'Hello');
    }

    public function test_drafts_are_private(): void
    {
        $this->page('about')->withBlocks(['title' => 'Live'])->withDrafts(['title' => 'Draft']);

        $this->assertDontSeeText($this->visit('/about'), 'Draft');
        $this->actingAsEditor();
        $this->assertSeeText($this->visit('/about'), 'Draft');
    }
}
```

**Set up the site and its content**

Set `$siteRoot` on your test class if the site lives outside the working directory. Set `$copySite = true` when a test writes to the site's files.

| Task | Example |
| --- | --- |
| Create a page and get its `PageBuilder` | `$page = $this->page('about', 'About')` |
| Add published blocks and unpublished drafts | `$page->withBlocks(['title' => 'Live'])->withDrafts(['title' => 'Draft'])` |
| Publish or hide the page | `$page->published()` or `$page->hidden()` |
| Update page fields | `$page->with(['title' => 'Team', 'sort' => 2])` |
| Set global blocks or site settings | `$this->globals(['footer' => 'Hello'])`, `$this->settings(['site_name' => 'Demo'])` |
| Check that a plugin loaded | `$this->assertPluginLoaded('gallery')` |
| Fake import map downloads without network access | `$this->fakeHttp([$url => $contents])` |
| Capture outgoing mail | `$mailer = $this->fakeMail()` |

You can chain `PageBuilder` calls. `with()` accepts `path`, `type`, `title`, `description`, `status`, `sort` and `meta`.

**Make requests and check responses**

| Task | Example |
| --- | --- |
| Sign in as an admin (default) or an editor | `$this->actingAsEditor()` or `$this->actingAsEditor(role: Role::Editor)` with `use Lapis\Auth\Role` |
| Switch on edit mode or return to guest access | `$this->withEditMode()`, `$this->asGuest()` |
| Test the login endpoint | `$this->attemptLogin($email, $password)` |
| Check which template handles a path | `$this->assertRouteResolves('about', 'about.php')` |
| Check that a path has no route | `$this->assertRouteMissing('gone')` |
| Visit a page or request an htmx fragment | `$response = $this->visit('/about')`, `$this->htmx('/blog', target: 'posts')` |
| Check visible or absent text | `$this->assertSeeText($response, 'Live')`, `$this->assertDontSeeText($response, 'Draft')` |
| Check part of a header | `$this->assertHeaderContains($response, 'Content-Type', 'text/html')` |
| Check whether the editor appears | `$this->assertSeeEditor($response)` or `$this->assertDontSeeEditor($response)` |
| Read the editor state for a page | `$this->editorState('/about')` |
| Check the page cache | `$this->assertCached('about')` or `$this->assertNotCached('about')` |

**Check blocks and images**

| Task | Example |
| --- | --- |
| Render a block in isolation | `$this->renderBlock('text', 'Hello')` |
| Check the live value even if a draft exists | `$this->assertBlock('about', 'title', 'Live')` |
| Require a draft with a specific value | `$this->assertDraft('about', 'title', 'Draft')` |
| Check the published value and require no remaining draft | `$this->assertPublished('about', 'title', 'Live')` |
| Create a temporary file as a `Tempest\Http\Upload` | `self::makeUpload('photo.png')` defaults to a 1×1 PNG. Pass `self::makeUpload($filename, $contents)` for custom bytes. |
| Generate an image and store it in the media library | `$photo = $this->upload('photo.jpg', self::image(1600, 900))` |
| Publish the image in a block | `$this->useImage('about', 'hero', $photo, 'Team')` |
| Find the rendered image by its alt text | `$img = $this->imageTag($this->visit('/about'), 'Team')` |
| Read dimensions or verify a variant | `$this->variantSize($img['src'])`, `$this->assertVariant($img['src'], 800, 450)` |

**Call the editor API**

After signing in, use `$api = $this->api()` to get an `ApiClient`. It sends JSON posts to `/_lapis/api/*` with the `X-Lapis-Token` header.

| Task | Example |
| --- | --- |
| Save a block by scope, name, value and type | `$api->saveBlock('global', 'footer', 'Hello', 'text', expectedVersion: 1)` |
| Report a tab's presence on a path in a locale | `$api->presence('/about', 'en', 'anna-tab-1')` |
| Remove the tab from the page | `$api->leavePresence('anna-tab-1')` |
| List pending drafts | `$api->pending()` |
| Publish or discard selected scopes | `$api->publish(['global'])` or `$api->discard(['global'])` |
| Save settings | `$api->saveSettings(['site_name' => 'Demo'])` |
| Create a page by path, title and type | `$api->createPage('blog/first', 'First', 'post')` |
| Test a missing CSRF token | `$api->post('publish', [], withToken: false)` |

**Check forms and data tables**

| Task | Example |
| --- | --- |
| Generate spam protection fields for a custom request | `$this->formToken()` |
| Submit a form with automatic tokens | `$this->submitForm('contact', $fields, from: '/contact')` |
| Check whether a submission was stored | `$this->assertFormSubmitted('contact')` or `$this->assertFormNotSubmitted('contact')` |
| Count submissions | `$this->assertSubmissionCount('contact', 1)` |
| Access a table | `$this->table('products')` |
| Check for matching records | `$this->assertRecordExists('products', $where)` or `$this->assertRecordMissing('products', $where)` |
| Count records | `$this->assertRecordCount('products', 1)` |

Forms and data tables have dedicated helpers so tests do not need to assemble spam tokens or query repositories by hand:

```php
public function test_contact_form_and_products(): void
{
    $this->submitForm('contact', [
        'name' => 'Ada',
        'email' => 'ada@example.com',
        'topic' => 'question',
        'message' => 'Hello!',
        'privacy' => '1',
    ], from: '/contact')->assertRedirect('/contact?form=contact#form-contact');

    $this->assertFormSubmitted('contact', ['email' => 'ada@example.com'])
        ->assertSubmissionCount('contact', 1);

    $this->table('products')->create(['name' => 'Yoga Pass', 'price' => 12_000]);

    $this->assertRecordExists('products', ['slug' => 'yoga-pass', 'available' => true])
        ->assertRecordMissing('products', ['slug' => 'other'])
        ->assertRecordCount('products', 1);
}
```

## Testing Lapis itself

Every test of the package runs inside the package, on its own fixture site (`tests/Fixtures/site`). None depends on an outside site:

```bash
composer install
composer test                 # Pest: unit and integration tests, on temporary storage

npm install && npx playwright install chromium
npm run e2e                   # Playwright: starts the fixture site with `php -S` on 127.0.0.1:8000
LAPIS_E2E_URL=https://lapis-fixture.test npm run e2e   # against a server you run yourself
```

The fixture site has its own entry point (`tests/Fixtures/site/public/index.php`) and console (`php tests/Fixtures/site/lapis`). The E2E run clears the fixture's content and uploads. Without a `.env` in the package, the tests write one with a throwaway key.

## Server databases

The package ships `phpunit.mysql.xml` and `phpunit.pgsql.xml` for disposable test servers. Both select `lapis_test`. Check the effective host, port and database first, including any exported `DB_*` variables. Set `DB_HOST`, `DB_PORT`, `DB_USERNAME` and `DB_PASSWORD` for your test server.

For your own PHPUnit configuration, put these entries inside the `<php>` element. Use `pgsql` for PostgreSQL:

```xml
<env name="ENVIRONMENT" value="testing"/>
<env name="DB_CONNECTION" value="mysql"/>
<env name="DB_DATABASE" value="bakery_test"/>
<const name="LAPIS_TEST_DATABASE" value="bakery_test"/>
```

`LapisTestCase` refuses a server reset unless `ENVIRONMENT` is `testing` and the PHP constant `LAPIS_TEST_DATABASE` exactly matches `DB_DATABASE`. The name must begin with a lowercase letter, use only lowercase ASCII letters, digits and underscores, end in `_test` or `_testing`, and fit in 63 characters. Confirm the name in your test configuration only. The check cannot tell two servers with the same database name apart.

To run the package's suites on dedicated test servers:

```bash
vendor/bin/pest -c phpunit.mysql.xml
vendor/bin/pest -c phpunit.pgsql.xml
```

## Lint and static analysis

[Mago](https://mago.carthage.software) checks the package at its strictest, and so do the plugins: every linter rule that applies is on (documentation, complexity, no side effects in conditions included), the analyzer runs with its strictness switches on (types, nulls, exceptions, dead code), and every level fails, down to notes. Every rule is listed in `mago.toml`, so an update of Mago cannot change one unnoticed. Tempest's formatter settings format the code.

A site made from the starter (`lapis/app`) gets a `mago.toml` too, as Tempest uses Mago: its default rules without those Tempest turns off (complexity metrics, a few style rules). Pages and components are templates and stay out of it: rendering them checks them.

```bash
composer format      # vendor/bin/mago fmt
composer lint        # vendor/bin/mago lint
composer analyze     # vendor/bin/mago analyze
composer check       # formatting, lint and analysis, then the tests
```

There is no baseline: every finding fails, and a finding is fixed, not set aside. Where a rule is wrong for a line or a class on purpose (a cohesive class over the complexity limits, a constructor of autowired services), a `@mago-expect` comment there says which rule and why. Exceptions that are bugs rather than cases for the caller (PHP's errors, `SiteCodeWasInvalid` for a broken site or plugin file, the container's) are `unchecked-exceptions` in `mago.toml`. Every other one is caught or named in a `@throws`. The analyzer leaves out `tests/`, because Pest binds `$this` in its test closures and Mago cannot follow that. The linter checks the tests too.

## Tempest workarounds

Lapis works around some Tempest behaviors. The list, with the tests that cover them: [Tempest workarounds](tempest-workarounds.md).
