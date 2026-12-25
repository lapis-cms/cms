---
title: Security
description: Review how Lapis protects accounts and pages, then check your server settings before launch.
section: Running a site
order: 50
---

# Security

Lapis enables the protections described below by default unless a section gives setup instructions. Before you go live, use the [server security checklist](deploy.md#security-checklist) to check your hosting configuration.

## Signing in

- Passwords are hashed with Argon2id (where PHP provides it) and rehashed on sign-in when settings change. Every sign-in check runs inside a 300 ms timelock, whether the account exists or not, to prevent timing probes.
- A new session id is issued on sign-in and on sign-out, against session fixation.
- Disabling an account or changing its password invalidates existing sessions on the very next request.
- "Sign out other devices" (editor `…` menu) ends every other session of your account and keeps this browser signed in. Admins can do the same for any account (Users panel: "Sign out everywhere") or run `user:sign-out <email>`. It reuses the password-change cut-off and is written to the audit log (`user.sessions_revoked`). Sessions are compared by the second, so one signed in within the same second as the cut-off survives it.
- Failed sign-ins are limited in the database. Within 15 minutes, 5 failed attempts are allowed per IP address and e-mail pair, and 20 per IP address. While a limit holds, even the right password does not sign in. Behind a proxy, set `TRUSTED_PROXIES` so that the visitor's own address is used (see [Behind a proxy](deploy.md#behind-a-proxy)). Without it, a forged `X-Forwarded-For` is ignored.
- Every sign-in (`auth.login`, with client IP and sanitized user-agent summary), failed attempt (`auth.login_failed`), lockout (`auth.lockout`), password reset request (`auth.password_reset_requested`), completed reset (`auth.password_reset`) and sign-out (`auth.logout`) is recorded in the [audit log](editor.md#the-audit-log). Passwords are never written to the log.
- When [e-mail](email.md) is configured, signing in from an IP address that does not appear in a user's earlier `auth.login` entries sends a security alert e-mail with the timestamp, IP address and advice to change the password if unexpected. The very first sign-in for an account never sends an alert. Set `notifyNewSignInIp: false` in `lapis.config.php` or `AUTH_NOTIFY_NEW_IP=false` in `.env` to turn these alerts off.

### Two-factor sign-in

Every account can add an authenticator app (any TOTP app: Google Authenticator, 1Password, Authy, Aegis…). Open **Account** in the editor's "more" menu:

1. Scan the QR code (or enter the key by hand: "Can't scan?").
2. Enter the 6-digit code the app shows. Only now is it on.
3. Save the ten recovery codes (`XXXX-XXXX`). They are shown once, with Copy and Download `.txt`, and you confirm that you saved them.

From then on, the password alone signs in nobody:

- The password step does not create a session. It starts a sign-in that waits at most 5 minutes for the code, and that session cannot open the editor or its API. Only the right code (or a recovery code, with "Use a recovery code instead") creates the real session, with a new session id. In PHP code, `Auth::attempt()` returns `false` while two-factor sign-in is pending, `Auth::challenge()` returns the pending challenge, and `Auth::completeChallenge()` finishes sign-in once a valid code is supplied.
- A code works once: Lapis remembers the 30-second step of the last one used and refuses it again. One step either side of the current one is accepted, for a clock that is off by up to 30 seconds.
- Wrong codes are throttled like wrong passwords: 5 per IP address and account in 15 minutes, 10 per account from all addresses together, and the shared 20 per IP address. The right code does not help while a limit holds.
- Turning it off and making new recovery codes (the old ones stop working) ask for the password or a current code.
- The secret is stored encrypted with `SIGNING_KEY` (changing the key breaks two-factor sign-in: reset the accounts afterwards), recovery codes only as keyed hashes. The QR code is made on your server: no library, no network request.

A user who lost the phone and the recovery codes is let in again by an admin (Users panel → **Reset 2FA**) or with `./lapis user:reset-2fa <email>`. Setting up, new codes, turning off and resets are in the audit log. The authenticator's name is the `site_name` setting, and `twoFactorIssuer` in `lapis.config.php` overrides it.

The tables (`user_factors`, `user_recovery_codes`) keep a `type` per factor, so a passkey can be added later beside the authenticator app.

## Restricting the editor by IP

By default, anyone can reach the sign-in page. To limit access to `/_lapis/*`, list the allowed IPv4 or IPv6 addresses and network ranges in `EDITOR_ALLOWED_IPS` or `editorAllowedIps` in `lapis.config.php`.

**Before you enable this restriction**, [configure your proxy](deploy.md#behind-a-proxy) if you use one. Set `TRUSTED_PROXIES` or `trustedProxies` in `lapis.config.php`. Otherwise, all visitors may appear to use the proxy's address.

Example: `EDITOR_ALLOWED_IPS=127.0.0.1,10.0.0.0/8,2001:db8::/32`. Replace these examples with your own addresses and CIDR ranges. An invalid entry prevents the site from starting.

Visitors outside the list receive `403 Forbidden` for sign-in, password reset, editor API and editor asset requests. They can still read public pages, but Lapis treats them as signed out. An empty list removes the address restriction.

When remote MCP is enabled (`mcp` in `lapis.config.php`), `/_lapis/mcp` inherits `editorAllowedIps` and requires OAuth 2.1 with PKCE or Bearer authentication (see [Remote security](mcp.md#remote-security)).

## The editor API

Every write of the editor API needs an `X-Lapis-Token` header, and it must come from the same origin, which the browser's `Sec-Fetch-Site` header proves. Page functions get the same cross-site protection, see [Page functions](page-functions.md#security).

## Content and uploads

- Rich text blocks and data columns are cleaned on the server with Symfony's HTML sanitizer using an allow-list.
- Uploaded SVGs are cleaned with an allow-list of drawing elements (no scripts, event handlers or external references). `./lapis media:clean-svg` runs the current sanitizer on existing files.
- Processed images have all metadata (such as EXIF and GPS coordinates) stripped.
- CSV exports of form submissions and the audit log neutralize leading formula characters (`=`, `+`, `-`, `@`, tab, CR) so spreadsheets do not execute untrusted cells.
- Links, settings and page meta URLs are checked so schemes such as `javascript:` are refused.
- Preview links and form time-trap tokens are signed with `SIGNING_KEY`, which `./lapis setup` writes to `.env` with private file permissions (`0600`).
- Downloaded import map packages are verified against the `integrity` hashes recorded in `importmap.php`.

## Headers

- `X-Content-Type-Options` and `Referrer-Policy` go out on every answer.
- `/_lapis/*` gets a strict Content-Security-Policy and `X-Frame-Options: DENY`.
- Pages rendered for editors never go into a shared cache.

The Content-Security-Policy of the visitors' pages is the site's own choice. Set it with the [`Headers` middleware](middleware.md#built-in-middleware).

### CSP nonces

Put `'nonce'` (or `{nonce}`) in your `Content-Security-Policy` or `Content-Security-Policy-Report-Only` header, and Lapis generates a fresh 128-bit cryptographic nonce on every request:

```php
<?php // pages/_middleware.php
use Lapis\Middleware\Headers;

return [
    new Headers([
        'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'nonce'",
    ]),
];
```

- Lapis replaces `'nonce'` and `{nonce}` with `'nonce-<value>'` in the response header.
- `<x-importmap />`, captcha scripts and the editor toolbar script receive the `nonce` attribute automatically.
- In your own templates, `$cms->nonce()` returns the request's nonce for inline scripts or styles (`<script nonce="{{ $cms->nonce() }}">`).
- In custom PHP code or middleware, `SecurityHeaders::cspWithNonce($policy, $nonce)` substitutes `'nonce'` and `{nonce}` placeholders with `'nonce-<value>'`.
- Cached pages never serve a stale nonce: on every cache hit, Lapis substitutes a fresh request nonce into both the HTML and the response header.

## Reviews

The holes found in security reviews are covered by tests in `tests/Feature/SecurityTest.php`.
