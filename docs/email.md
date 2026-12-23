---
title: E-mail
description: With mail configured in .env, Lapis sends password resets, invitations and form notifications. Without it, these features stay off.
section: Running a site
order: 30
---

# E-mail

Lapis sends automatic e-mails when mail is configured in `.env`:

- Password reset links and invitations for new users.
- Notifications for [forms](forms.md).
- [Error notifications](deploy.md#error-notifications) (`ERROR_NOTIFY_TO`).
- New sign-in IP security alerts (`notifyNewSignInIp` or `AUTH_NOTIFY_NEW_IP`, see [Signing in](security.md#signing-in)).
- Editorial approval review notifications to active admins when an editor submits drafts under `requireApproval: true` (see [Editorial approval workflow](editor.md#editorial-approval-workflow)).

Without mail configured, these features stay off: the login page shows no "Forgot your password?" link, and passwords are set from the console with `./lapis user:password`.

## Configuration

Add the SMTP server and the sender to `.env`:

```
MAIL_SMTP_HOST=smtp.example.com
MAIL_SMTP_PORT=587
MAIL_SMTP_USERNAME=…
MAIL_SMTP_PASSWORD=…
MAIL_SENDER_EMAIL=hello@example.com
MAIL_SENDER_NAME="Example Ltd."
BASE_URI=https://example.com     # the link in the e-mail is built from this
```

> [!NOTE]
> The links in the e-mails are built from `BASE_URI`, never from the request. Set it to the site's public HTTPS address.

`./lapis doctor` shows whether mail is configured.
