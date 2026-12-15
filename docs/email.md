---
title: E-mail
description: With mail configured in .env, Lapis sends password resets, invitations and form notifications. Without it, these features stay off.
section: Running a site
order: 30
---

# E-mail

Lapis sends e-mail for a few things: password reset links, invitations for new users, the notifications of [forms](forms.md), and [error notifications](deploy.md#error-notifications) (`ERROR_NOTIFY_TO`). All of them need mail configured in `.env`. Without it, these features do not exist: the login page shows no "Forgot your password?" link, and passwords are set from the console with `./lapis user:password`.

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
