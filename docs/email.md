---
title: E-mail
description: Set up email for password resets, invitations, draft reviews and form notifications.
section: Running a site
order: 30
---

# E-mail

Configure email in `.env` to enable these automatic messages:

- Password reset links and invitations for new users.
- Notifications for [forms](forms.md).
- [Error notifications](deploy.md#error-notifications) (`ERROR_NOTIFY_TO`).
- New sign-in IP security alerts (`notifyNewSignInIp` or `AUTH_NOTIFY_NEW_IP`, see [Signing in](security.md#signing-in)).
- Alerts to active admins when editors submit drafts for review. Enable [editorial approval](editor.md#editorial-approval-workflow) with `requireApproval: true`.

If you skip email setup, Lapis hides the “Forgot your password?” link. Use `./lapis user:password` in the console to reset a password.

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
