---
title: The editor and users
description: Edit and preview a page, review changes and publish drafts. Admins can also manage accounts and check the activity log.
section: Running a site
order: 10
---

# The editor and users

Sign in at `/_lapis/login`. The toolbar appears at the bottom of the page. Turn on editing and select the text or image you want to change.

Open **Drafts** to review your changes. You can discard them, publish them or submit them for approval if your site requires it. If you collapse the toolbar, it stays collapsed when you change pages.

If you manage the site, see [Users, roles and the log](#users-roles-and-the-log) to set permissions and review activity. Admins can also edit [global settings](settings.md).

Open **Page** to change the current page's title, path, type, description, sharing image or visibility. Open **Pages** to create a page or search titles, paths, descriptions and block content, including unpublished drafts. Matching snippets are highlighted.

![The Pages panel on the Crumb Bakery site](images/editor-pages.webp)

Deleting a page moves it to the trash immediately. Click **Undo**, or open **Pages → Trash** to restore or permanently delete it. The page keeps its content and revision history until permanent deletion or cleanup after 30 days by `pages:prune-trash`.

These keyboard shortcuts work everywhere on the page:

| Keys | Action |
|---|---|
| `Ctrl+S` | Save |
| `Ctrl+Shift+S` | Publish |
| `Ctrl+E` | Editing on or off |
| `Ctrl+Z` | Undo |
| `Ctrl+Shift+Z` or `Ctrl+Y` | Redo |
| `?` | Open Help panel (outside text fields) |
| `Esc` | Close the panel or responsive preview |

On a Mac, `⌘` works in place of `Ctrl`.

## Undo and redo

Use the toolbar arrows or the shortcuts above to undo or redo up to 50 steps while the page is open. Each automatic save counts as one step. This includes edits to text, formatting, images and links, as well as adding, moving or removing items and sections.

Lapis checks for newer edits by other people before it saves each step as a draft. A message tells you which block changed.

If you make a new edit, you can no longer redo the steps you undid. Publishing clears the undo history for the published changes.

Inside a text block, `Ctrl+Z` first undoes your typing there, as the browser does. Once the block is back to how it was when you clicked into it, the next `Ctrl+Z` undoes the page's previous step. In a field of a panel or a dialog, the shortcuts only ever undo the field's own typing.

## Reviewing changes and history

Before publishing, the Drafts panel shows each modified block with an inline diff against the live version. Additions are highlighted and underlined, deletions are struck through, and image, link and repeat blocks summarize what changed.

![Drafts comparing bakery edits with published content](images/editor-drafts.webp)

Focus a block and open **History**. Expand an older revision to compare it with the published version or the preceding revision. **Restore** creates a draft for review.

![History for a bakery block with an earlier revision](images/editor-history.webp)

## Formatting text and links

Select a rich text block to open the formatting bar. Use it for bold or italic text, headings, lists and quotes.

To add a link, select the text and choose **Link**. Enter a URL or search for a page on your site. You can also choose to open the link in a new tab or remove an existing link.

## Responsive preview

Click **Preview** in the toolbar (or inside **More tools** on narrow screens) to inspect how the current page looks across screen sizes before publishing.

- Switch between **Mobile** (`375 × 812`), **Tablet** (`768 × 1024`), and **Desktop** (`1280 × 800`), or toggle **Rotate** between portrait and landscape.
- Drag the handle on the right edge of the frame (or use the Left and Right arrow keys on the handle) to test any breakpoint width from `280 px` to `1920 px`.
- Lapis saves pending changes first. The preview shows your latest drafts without the toolbar or editing outlines.
- Press `Esc` or click **Back to editing** to return to the page.

![Crumb Bakery at a narrower screen size in responsive preview](images/editor-preview.webp)

## Help for editors

Press `?` anywhere outside a text field, or choose **Help** in the toolbar's menu, to open the Help panel: a short guide and every keyboard shortcut. The first time an editor opens a site in a browser, a one-time tip explains clicking to edit, drafts and Publish.

To add instructions for your editors, create `help.md` in the project root. To use a different file, set `editorHelp: 'docs/editor-help.md'` in `lapis.config.php`. Your instructions appear at the top of **Help**, visible only to editors.

Use Markdown. Lapis removes raw HTML and applies the same checks as for rich text blocks. To explain a single field, use the [block's `help` attribute](blocks.md).

## Working with images

Editors upload images by dragging them onto an image block or into the media library, and they give each one an alt text. Lapis sanitizes uploaded SVGs, so scripts, event handlers and external references are removed. See [Images and media](images.md).

## If saving fails

What an editor types is also kept by the browser until the server has it:

- When the browser is offline or the server answers with an error, a lasting notice says so, and saving retries by itself.
- When the session has expired, the pending changes are saved after "Sign in in a new tab".
- When the tab is closed before that, the changes come back the next time it is opened.

## Two editors on one page

An amber dot beside the page status tells you when someone else is editing the same page in the same language. Point to the dot to see all names. If you have the page open twice, the message says “You also have this page open in another tab”.

Each visible tab updates its status every 15 seconds and reports when it closes. Lapis stops counting a tab after 45 seconds without an update.

Saving never overwrites someone else's work unnoticed. Every block has a version, and the editor sends the version it loaded with each save. When someone else saved the block in between, nothing is saved and a dialog shows both versions with who saved theirs and when:

- **Use their version** drops your edit of that block and shows theirs.
- **Keep my version** saves yours over theirs.

There is no third way out of the dialog, so an edit is never left half saved.

**For developers:** Send `expected_version` with `POST /_lapis/api/block` to detect conflicting edits. If you omit it, the save skips this check.

- A successful response includes the new `version`.
- If someone has saved a newer version, the server returns `409 Conflict` with `current_value`, `current_version`, `updated_by` and `updated_at`. Compare the changes before you use `force: true` to overwrite the newer version.
- In tests, call `$this->api()->saveBlock($scope, $name, $value, expectedVersion: 3)` and `$this->api()->presence('/about', 'en', $tabId)`.

## How to recognise a draft

The editor runs in a Shadow DOM, so the page's CSS does not affect it.

Look for a dotted outline around a draft. It changes to dashes when you point to the block and a solid line when you select it. Draft markers are pale blue. The white **Publish** button appears in the blue toolbar at the bottom of the screen.

The typeface is Schibsted Grotesk (SIL OFL 1.1), shipped in `resources/editor/fonts`, so no CDN is used. Light and dark mode follow the system.

## Users, roles and the log

### Roles

Every account has one of two roles:

- `admin` may do everything.
- `editor` works with the content: pages, blocks, publishing, media, data and form submissions.

Only admins change the global settings, the users, the redirects and the 404 log, and only they read the audit log. The API checks the role, and the editor hides what the role may not do.

Create editors in the Users panel, or with `./lapis user:create --role=editor`.

### Editorial approval workflow

By default, both editors and admins can publish drafts directly. To require an admin to review changes before they go live, enable `requireApproval` in `lapis.config.php`:

```php
return new LapisConfig(
    requireApproval: true,
);
```

When enabled:

- Editors edit drafts as usual, but cannot publish or schedule directly. The toolbar's primary button changes to **Submit for review**, where they can attach an optional note for the reviewer.
- Admins can still publish directly at any time. Pending review requests appear at the top of the Drafts panel with inline diffs, the editor's note, and **Approve & publish** or **Request changes** actions.
- Approving publishes the submitted scope's drafts and logs `review.approved`. Requesting changes keeps drafts intact, stores the reviewer's comment, and displays a feedback banner to the editor in the Drafts panel.
- When [e-mail](email.md) is configured, active admins receive a notification whenever an editor submits drafts for review.

### The Users panel

Admins manage the accounts in the Users panel. A new user gets a generated password to pass on, and when [e-mail](email.md) is configured, an invitation by e-mail too. Admins change the role of an account, disable or enable it, or delete it. A disabled account is signed out at once and cannot sign in.

The site always keeps at least one active admin, and nobody can demote, disable or delete their own account.

A `2FA` badge marks the accounts with [two-factor sign-in](security.md#two-factor-sign-in) on. For a user who lost their phone and recovery codes, an admin presses **Reset 2FA** (after a confirmation), or runs `./lapis user:reset-2fa <email>`. Resetting your own account is refused: turn your own off in the Account panel.

Admins can also press **Sign out everywhere** on any account to revoke all of its active sessions and MCP tokens immediately (or run `./lapis user:sign-out <email>`), see [Signing in](security.md#signing-in).

### The Account panel

Everyone, editors too, finds **Account** in the toolbar's "more" menu (the `…` button), above Sign out. It sets up two-factor sign-in, makes new recovery codes and turns it off, and includes **Sign out other devices** to end every other active session for your account while keeping the current browser signed in.

When [MCP](mcp.md) is enabled (`mcp: true` or `mcp: 'read-only'` in `lapis.config.php`), the Account panel also shows **Connected AI assistants**. From there you can copy the `/_lapis/mcp` endpoint URL, view connected OAuth clients with their scope and last-used time, click **Disconnect** to revoke a client, and create named personal Bearer keys (`lapis_pat_…`) for tools that do not use OAuth.

### The audit log

Admins can filter the **Log** panel by user and event type. Lapis records publication, but saving a block draft does not create a log entry.

| Event type | What the log shows |
|---|---|
| Pages | Who created, edited, published, discarded, trashed, restored or deleted content |
| Site management | Changes to settings, media, data records and users |
| Account security | Sign-ins, failed attempts, lockouts, password resets, sign-outs and session revocations (`user.sessions_revoked`) |
| Reviews and forms | Review actions (`review.*`), custom form changes (`form.*`) and GDPR erasures (`gdpr.erased`) |
| Remote access | Backup downloads (`backup.pulled`) and MCP writes or authentication events (`mcp.*`) |

Entries are kept for `auditLogDays` (365 by default), and `log:prune` removes older ones daily with `schedule:run`. Admins can export the log as CSV or JSON from the Log panel, or from the console with `./lapis log:export --format=csv --output=audit.csv`, optionally filtering with `--action`, `--from` and `--to` (`YYYY-MM-DD`).

### In code

To check permissions in your own code, use `$auth->can('settings')` and `$auth->role()`, or protect a page with `new RequireRole(Role::Admin)`. For log entries of your own, take `Lapis\Audit\AuditLog` from the container and call `$auditLog->record('my.action', $subject, $url, $detail)`.
