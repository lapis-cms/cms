---
title: Handing over to a client
description: Set up editor accounts, choose who can publish and help your client practise editing and restoring content.
section: Getting started
order: 50
---

# Handing over to a client

Before handing over Crumb Bakery, ask the person who updates the site to change Saturday's opening hours. Watch where they hesitate. Use that first edit to check permissions, instructions and publishing together.

## Decide what the bakery can change

On the [opening hours page](first-website.md), keep the heading in HTML and add a hint to the existing paragraph. Keep its name so the saved hours still appear.

```html
<x-block name="hours" tag="p" help="Include the day and both opening and closing times.">
    Tuesday to Saturday, 7 am to 2 pm
</x-block>
```

Walk through the other pages and shared blocks too. A change to a shared footer can appear on every page. An editor can also manage pages, media, data and form submissions. Check that this level of access is appropriate.

## Give each person an account

Keep your admin account separate. On the deployed site, open **Users** and choose the `editor` role, or run this in the site directory:

```bash
./lapis user:create --role=editor
```

Send the client the site's `/_lapis/login` address and share the initial password securely. Have them sign in, change their password in **Account** and set up [two-factor sign-in](security.md). Check that they can edit the hours and cannot access global settings.

## Agree on who publishes

By default, editors can publish. If an admin needs to check drafts first, add this argument to the existing `new LapisConfig(...)` in `lapis.config.php`:

```php
requireApproval: true,
```

Test the approval process with both accounts:

1. As the editor, choose **Submit for review**.
2. As the admin, open **Drafts** and choose **Request changes**. Tell the editor what to change.
3. As the editor, make the correction and submit it again.
4. As the admin, compare the draft with the published page and choose **Approve & publish**.

You can enable [email notifications](email.md). Approval applies to publishing drafts. Moving a page to the trash still takes effect immediately.

For feedback from someone without an account, create a preview link in **Page**. Anyone with the link can see that page with its drafts for three days. Share it privately.

## Leave instructions in Help

Create `help.md` in the project root. For a bakery that publishes its own changes, start with:

```markdown
## Changing our hours

1. Open /hours and click the times below the heading.
2. Enter the new hours. Include the date for a holiday closure.
3. Open Preview and choose Mobile. Check that the days and times are easy to read.
4. Open Drafts and check the changes. Click Publish.
5. Open /hours in a private window to check the published hours.
```

If approval is on, replace the last two steps with **Submit for review** and name the reviewer. Ask the client to find these instructions in **Help**.

## Practise recovery

On a test site, publish two versions of the hours. Focus the paragraph, open **History**, expand the earlier version and choose **Restore**. Check the restored draft before publishing or submitting it for review.

To prepare for a server failure:

1. Set up [cron](deploy.md#first-install) for [site backups](deploy.md#backups). Run `./lapis backup:list` after the first scheduled backup.
2. Verify an offsite copy and practise restoring it on an isolated system.
3. Store the code, `composer.lock` and original production `SIGNING_KEY` securely and separately from the backup.
4. Agree on who checks for failed backups and whom the bakery should contact for help.
