---
title: Deploying
description: Check your server, install Lapis, configure nginx or Apache, and plan updates and backups.
section: Running a site
order: 40
---

# Deploying to a production server

Before you deploy, check the [hosting requirements](#what-the-host-needs). For an existing installation, go to [Updating](#updating) or [Backups](#backups).

Lapis runs on PHP without a Node.js build step. By default, `storage/` holds both the SQLite database and uploaded files. Keep this folder across deployments. If you use MySQL or PostgreSQL, [configure the database](#the-database) before setup.

## What the host needs

- PHP 8.5 or newer, CLI too (over SSH or the host's console).
- Required extensions: `pdo_sqlite` (or `pdo_mysql` or `pdo_pgsql` for [another database](#the-database)), `dom`, `intl`, `phar` and `zlib`. Archive backups need both `phar` and `zlib`. If either is missing, `doctor` fails, including the final check in `deploy`.
- Recommended: `gd` with WebP (image variants, or `imagick` with `IMAGE_DRIVER`, see [Images](images.md)) and `exif` (rotating phone photos).
- HTTPS. The editor cannot save without it: browsers only send the `Sec-Fetch-Site` header on secure connections, and the CSRF protection requires it.
- **A persistent file system.** The database and the uploads are files, see the warning below.
- Cron (daily backup, scheduled tasks).
- **Recommended PHP memory limit: `memory_limit = 256M`.** A page request uses about 2–3 MB with OPcache. Processing a photo takes more memory. Run `./lapis doctor` to see the largest image your server accepts.

Approximate memory use when processing photos:

| Photo resolution | Memory |
|---|---|
| 12 megapixels | 70 MB |
| 24 megapixels | 115 MB |
| 48 megapixels | 210 MB |

With the default `128M` limit, you can upload photos up to about 25 megapixels. At `256M`, the limit rises to about 57 megapixels. Lapis rejects larger images and shows an error message.

Run `./lapis doctor` on the server to check the PHP environment, storage permissions and scheduler. Confirm separately that storage persists across deployments.

> [!WARNING]
> Where the file system is wiped on every deploy or restart, as on many PaaS hosts and in containers without a persistent volume, the content would be lost. On such a host, mount a persistent volume for the `storage/` folder.

## First install

```bash
git clone … site && cd site          # or upload the files
composer install --no-dev --optimize-autoloader
```

**Choose the database before running `./lapis setup`.** Lapis creates tables on boot and setup creates the first account in the configured database. SQLite needs no settings. For MySQL or PostgreSQL, create a dedicated database and add [the connection settings](#the-database) to `.env` first.

Run `./lapis setup` to prepare storage, install vendor assets and generate a missing `SIGNING_KEY` in `.env`. For production recovery, restore the [original signing key](#backups) before setup. On an empty user table, setup prompts for the first **admin** account. Noninteractive setup skips this step. Run `./lapis user:create` later in a terminal to create the admin.

Set the following production values in `.env`, keeping the actual signing key:

```
ENVIRONMENT=production
# Keep the existing SIGNING_KEY line unchanged
BASE_URI=https://example.com

# optional: switch Lapis's caches off (on in production by default)
# CACHE_LAPIS_PAGES_ENABLED=false
# CACHE_LAPIS_LOADERS_ENABLED=false

# optional: behind a proxy / load balancer / CDN: see "Behind a proxy" below
# TRUSTED_PROXIES=10.0.0.0/8

# optional: when set, the login page shows "Forgot your password?"
MAIL_SMTP_HOST=smtp.example.com
MAIL_SMTP_PORT=587
MAIL_SMTP_USERNAME=…
MAIL_SMTP_PASSWORD=…
MAIL_SENDER_EMAIL=hello@example.com
MAIL_SENDER_NAME="Example"

# optional: alerts on 5xx errors, uncaught exceptions, and failed daily backups
# ERROR_NOTIFY_TO=ops@example.com
# ERROR_NOTIFY_WEBHOOK=https://hooks.slack.com/services/…
# ERROR_NOTIFY_COOLDOWN=900

# optional: API key for detailed /up health checks and API-key-protected routes
# LAPIS_API_KEY=…

# optional: restrict /_lapis/* to specific IP addresses or CIDR ranges
# EDITOR_ALLOWED_IPS=127.0.0.1,10.0.0.0/8

# optional: turn off new sign-in IP security alerts (on by default when mail is configured)
# AUTH_NOTIFY_NEW_IP=false

# optional: disable Packagist update checks in ./lapis doctor
# LAPIS_UPDATE_CHECK=0
```

Then:

```bash
./lapis deploy        # vendor assets, compiled assets, public/uploads link, cache clear, checks
```

`deploy` stops at the first failed command and exits with an error. If a plugin reports a build failure before compilation, `assets:compile` leaves `public/assets` unchanged. Later failures, including a failed `doctor` check, do not roll back completed steps.

Finally, add the cron line (`crontab -e`). It runs every minute, and the daily backup is made once a day:

```
* * * * * cd /path/to/site && php lapis schedule:run
```

## The database

SQLite is the default: `storage/content/lapis.sqlite`, nothing to set up. MySQL 8.0.13 or newer and PostgreSQL 14 or newer work too, with these in `.env`:

```
DB_CONNECTION=mysql                  # sqlite (the default), mysql or pgsql
DB_HOST=127.0.0.1
DB_PORT=3306                         # 5432 for PostgreSQL
DB_DATABASE=lapis
DB_USERNAME=lapis
DB_PASSWORD=…
```

The database must exist, Lapis creates the tables in it on boot. On MySQL, create it with `utf8mb4` (`CREATE DATABASE lapis CHARACTER SET utf8mb4`).

To move a site to another database, back it up (`./lapis backup`), set `DB_CONNECTION` and the rest, then restore the backup (`./lapis backup:restore <name>`). A backup from any of the three restores into any of them.

## Web server

The document root is the **`public/`** folder. Everything else (`storage/`, `.env`, `vendor/`) stays outside it.

### nginx

```nginx
server {
    listen 443 ssl http2;
    server_name example.com;
    root /var/www/site/public;
    index index.php;

    # Compiled assets and image variants: their names contain a content hash.
    location /assets/ { expires max; add_header Cache-Control "public, immutable"; try_files $uri /index.php?$query_string; }
    # Uploads: files only, never run as PHP (^~ wins over the \.php$ location below),
    # and an SVG opened directly cannot run script or load anything.
    location ^~ /uploads/ {
        expires 30d;
        add_header X-Content-Type-Options nosniff always;
        location ~ /\. { deny all; }
        location ~* \.svg$ {
            add_header X-Content-Type-Options nosniff always;
            add_header Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox" always;
        }
        location ~* \.(php|phtml|phar)$ { return 404; }
        try_files $uri /index.php?$query_string;
    }

    # OAuth discovery for remote MCP. Forward only these exact paths.
    location = /.well-known/oauth-protected-resource { rewrite ^ /index.php last; }
    location = /.well-known/oauth-protected-resource/_lapis/mcp { rewrite ^ /index.php last; }
    location = /.well-known/oauth-authorization-server { rewrite ^ /index.php last; }
    location ~ /\. { deny all; }

    location / { try_files $uri /index.php?$query_string; }

    location ~ \.php$ {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        fastcgi_pass unix:/run/php/php8.5-fpm.sock;
    }

    client_max_body_size 20m;   # at least maxUploadMb of lapis.config.php
}
```

### Apache (`public/.htaccess`)

```apache
Options -Indexes
RewriteEngine On

RewriteCond %{REQUEST_FILENAME} !-f
RewriteRule ^ index.php [L]

# Uploads are files, never scripts.
RewriteRule ^uploads/.*\.(php|phtml|phar)$ - [F,L,NC]

<IfModule mod_headers.c>
    <FilesMatch "\.(css|js|woff2|webp|avif|jpg|png|svg)$">
        Header set Cache-Control "public, max-age=31536000, immutable"
    </FilesMatch>
    # An SVG opened directly cannot run script or load anything.
    <FilesMatch "\.svg$">
        Header set Content-Security-Policy "default-src 'none'; style-src 'unsafe-inline'; sandbox"
        Header set X-Content-Type-Options "nosniff"
    </FilesMatch>
</IfModule>
```

If the host runs PHP for every `.php` file (most shared hosts), also turn it off inside the uploads folder, e.g. in the virtual host: `<Directory /var/www/site/storage/uploads> php_admin_flag engine off </Directory>` (with PHP-FPM: `<FilesMatch \.php$> SetHandler none </FilesMatch>`).

### Security checklist

- `BASE_URI` starts with `https://`: only then does the session cookie get `Secure` (`./lapis doctor` fails without it in production). Redirect plain HTTP to HTTPS in the web server.
- Uploads are never executed and SVGs get the CSP above. Lapis already cleans every SVG on upload (an allow-list of drawing elements), and the header is a second line of defense. After a Lapis update with a stricter cleaner, `./lapis media:clean-svg` cleans the existing ones again.
- `importmap.php` holds a hash (`integrity`) for every downloaded package. `importmap:install` refuses a download that differs, and `doctor` reports a vendor file changed on disk.
- Only restore backups you made: `backup:restore` refuses archives with anything besides the database and uploads, and skips uploads with other extensions, but the database itself (accounts included) is taken as it is.

On shared hosting, ask your provider to point the domain to `public/` or allow a symbolic link to that directory. Moving `index.php` alone leaves compiled assets in `<project>/public/assets` and the uploads link in `<project>/public/uploads`.

If your host requires a separate `public_html/` directory:

1. Keep the project outside `public_html/`.
2. Update the autoloader path and project root in the `index.php` that the server uses.
3. Synchronise public files and compiled assets after each deployment.
4. Recreate the link to `storage/uploads/` in `public_html/` and apply the same upload protections.

### Behind a proxy

Behind Cloudflare, a load balancer or a reverse proxy, every request comes from the proxy's address, so sign-in limits, `RateLimit` and password-reset limits would share one counter for all visitors. Tell Lapis which proxies to believe, and it reads the visitor's address from their `X-Forwarded-For` header:

```
TRUSTED_PROXIES=10.0.0.5,172.16.0.0/12,2001:db8::/32   # IPs and IPv4/IPv6 ranges
TRUSTED_PROXIES=private                                # the server's own network (Docker, Fly, Railway)
TRUSTED_PROXIES=*                                      # any peer: only when the server accepts connections from the proxy alone (e.g. a CDN, with the firewall closed to everyone else)
```

Or in `lapis.config.php`: `new LapisConfig(trustedProxies: ['10.0.0.0/8'])`. Nothing is trusted by default: without it the header is ignored, so a visitor cannot pick their own address. The chain is read from the right, skipping trusted proxies. The first other address is the visitor, and anything that is not a valid IP is ignored. Only the address of the connecting server decides whether the header is believed, so do not trust a proxy that does not really sit in front of the site. The same list decides whether `X-Forwarded-Proto: https` is believed (for the sitemap when `BASE_URI` is not set).

## Updating

```bash
git pull
composer install --no-dev --optimize-autoloader
./lapis deploy
```

The database schema updates itself on every boot. Before an update a manual backup is a good idea: `./lapis backup --name=before-update`.

## Backups

`./lapis backup` writes a `.tar.gz` to `storage/backups/` containing uploads and a consistent database snapshot: `database.sqlite` for SQLite or `database.json` for MySQL and PostgreSQL. `./lapis backup --uploads=false` writes the snapshot directly as a standalone `.sqlite` or `.json` file.

**Save your code and secrets separately.** The backup excludes `.env`, site configuration, templates, source assets, plugins and dependencies.

- Keep the project and `composer.lock` in version control.
- Store the original production `SIGNING_KEY` securely off the server, separate from the backups.
- Restore the original key before bringing production back online. A new key invalidates sessions and cannot decrypt existing two-factor secrets or verify recovery codes.

Cron runs `backup:daily` and keeps the latest 14 automatic backups by default (`backupKeep`). Named backups (`--name=…`) are never pruned automatically. With [error notifications](#error-notifications) configured, a failed daily backup sends a `backup.failed` alert and exits with an error.

To restore, put the trusted backup in `storage/backups/`, run `./lapis backup:list`, then `./lapis backup:restore <name>`. Back up the current site first. The command asks for confirmation unless you pass `--force`.

- Lapis refuses backups containing unknown migrations. Update the site code, Lapis and plugins first. Restore replaces rows in matching tables, including user accounts, using only columns present in both schemas. The destination keeps its migration history and tables absent from the backup.
- After the database transaction commits, Lapis copies allowed uploads over matching paths and reports skipped file types. Files absent from the archive remain in place. A database-only restore leaves uploads untouched. A file-copy failure cannot roll back the database.

> [!WARNING]
> Copy the backups off the server too, because if the server is lost, so are its backups. Lapis uploads them for you (below), or pull them from another machine: `rsync -a server:/var/www/site/storage/backups/ ./lapis-backups/`.

### Offsite backups

With `backupOffsite` in `lapis.config.php`, every `./lapis backup` and `backup:daily` uploads the new backup there as well, and keeps the latest `backupKeep` automatic backups there too. The local backup is never touched by the upload.

```php
use Lapis\Backup\S3Target;
use Lapis\Backup\SftpTarget;

return new LapisConfig(
    backupOffsite: S3Target::fromEnv(),   // or SftpTarget::fromEnv()
);
```

The keys stay in `.env`. Without them (on your own machine, for example) `fromEnv()` gives `null` and offsite backups are off. A half-filled set, such as a bucket without a key, stops the site with `SiteCodeWasInvalid` so the mistake shows at once.

**S3-compatible storage** (AWS S3, Cloudflare R2, MinIO, Backblaze B2, DigitalOcean Spaces, Hetzner Object Storage). Requests are signed with AWS Signature Version 4, no SDK is needed.

```ini
BACKUP_S3_BUCKET=my-site-backups
BACKUP_S3_KEY=…
BACKUP_S3_SECRET=…
# Not on AWS: the provider's endpoint, e.g. Cloudflare R2:
BACKUP_S3_ENDPOINT=https://<account-id>.r2.cloudflarestorage.com
# AWS and B2 need their region, R2 takes auto. Default: us-east-1
BACKUP_S3_REGION=auto
# Optional: a folder in the bucket
BACKUP_S3_PREFIX=example.com
# Optional: true puts the bucket in the path (the default with an endpoint), false in the host name
BACKUP_S3_PATH_STYLE=true
```

Give the key only the rights it needs on that bucket: list, put and delete objects.

**SFTP** runs the `sftp` command of OpenSSH, with a key and no password prompt. Connect once by hand (`sftp -P 22 backup@backups.example.com`) so the host is in `known_hosts`, because the batch mode never accepts an unknown host.

```ini
BACKUP_SFTP_HOST=backups.example.com
BACKUP_SFTP_USER=backup
# Optional. Defaults: backups (in the user's home folder), 22, ssh's own keys
BACKUP_SFTP_PATH=backups/example.com
BACKUP_SFTP_PORT=22
BACKUP_SFTP_KEY=/home/deploy/.ssh/backup_ed25519
```

When an upload fails, `backup:daily` keeps the local backup, writes the error to the output and to `storage/logs`, and exits with an error, so cron's mail tells you. `./lapis backup:push <name>` uploads an existing backup again, `./lapis backup --offsite=false` makes one only on the server, and `./lapis doctor` shows whether the target answers.

Anything else (a webhook, another storage) listens to the `Lapis\Events\BackupCreated` event, which has the file's `path`, `name`, `size` and `createdAt`. Or write a class that implements `Lapis\Backup\OffsiteTarget` (`name()`, `upload()`, `list()` and `delete()`) and set it as `backupOffsite`.

### Pulling content from production

To copy the live database and uploads into a local or staging checkout, configure a dedicated pull API key (at least 16 characters) on the production server:

```bash
php -r 'echo bin2hex(random_bytes(24)), "\n";'
```

Add the generated key to `.env` on the production server (separate multiple keys with commas to rotate them without downtime):

```ini
LAPIS_PULL_KEY=your-generated-key
```

On your local or staging machine, add the remote URL and the same key to `.env`:

```ini
LAPIS_PULL_URL=https://example.com
LAPIS_PULL_KEY=your-generated-key
```

Then pull the content:

```bash
./lapis pull
```

By default, `pull` saves a local backup in `storage/backups/pre-pull-….tar.gz` before restoring the remote content. After the restore, it clears the page and loader caches.

**Check the destination before using `--force`.** This flag skips confirmation and allows the restore even when `APP_ENV=production` or `ENVIRONMENT=production`. Without it, Lapis refuses to run on production.

Other options:

- Pass the address and key directly: `./lapis pull https://example.com --key=…`.
- Skip uploaded files: `--uploads=false`.
- Skip the local safety backup: `--no-backup`.

If a firewall or web application firewall protects the remote site, allow `POST /_lapis/api/backup/download`. The remote site records each download in its audit log as `backup.pulled`.

> [!TIP]
> `LAPIS_PULL_KEY` is separate from `LAPIS_API_KEY`. A general `LAPIS_API_KEY` cannot download backups and receives a 403 response.

## Error notifications

By default, errors are only written to `storage/logs/lapis-*.log`. Set one or both variables in `.env` to receive alerts on uncaught exceptions, 5xx responses, and failed daily backups (`backup:daily`):

```
ERROR_NOTIFY_TO=ops@example.com,dev@example.com   # needs e-mail configured in .env
ERROR_NOTIFY_WEBHOOK=https://hooks.slack.com/…    # http:// or https:// JSON webhook
ERROR_NOTIFY_COOLDOWN=900                         # seconds per error fingerprint (0 = no throttling)
```

- **Throttling:** Repeated occurrences of the same error (`exception + file + line`, or `backup:failed`) are suppressed during the `ERROR_NOTIFY_COOLDOWN` window (15 minutes by default) so bursts do not flood inboxes or chat channels.
- **Noise filtering:** 4xx client errors (404, validation, auth), intentional maintenance responses (`./lapis down`), and non-fatal PHP notices or deprecations are never sent.
- **Webhook payload:** JSON POST with `event` (`error` or `backup.failed`), `site`, `url` (when handling an HTTP request, without query strings), `exception`, `message`, `file`, `line`, `timestamp`, and a `text` summary for Slack and generic webhooks.
- **Safety:** Notification errors are logged and never affect the visitor's response or command exit code.

You can also configure or disable alerts in `lapis.config.php` using `errorNotifications` (`ErrorNotifications` or `false`), see [Global settings](settings.md#all-options-in-lapisconfigphp).

## Health check (/up)

`GET /up` is a built-in endpoint for uptime monitors and load balancers. Every response includes `Cache-Control: no-store, no-cache, must-revalidate` and `X-Robots-Tag: noindex, nofollow`.

- **Anonymous requests** return `200` with `{"status":"ok"}` when healthy, `503` with `{"status":"error"}` when any `Doctor` check fails, or `503` with `{"status":"maintenance"}` while `./lapis down` is active. Paths, versions and failure reasons are never leaked.
- **Authenticated requests** with `LAPIS_API_KEY` (`Authorization: Bearer <key>` or `X-Api-Key: <key>`) add `timestamp` (UTC ISO-8601) and `checks` (`[{"status","name","message"}]` from `Doctor::checks()`). Sending an invalid key returns `401` with `{"status":"unauthorized"}`.

## Static export

A site that only shows content can go live as plain files, on any static host (Netlify, GitHub Pages, an S3 bucket, a CDN). `./lapis export` renders the public site, as a visitor sees it, into a folder:

```bash
./lapis assets:compile
./lapis export --base-url=https://example.com --clean
```

| Option | Meaning |
|---|---|
| `--output=dist` | the folder to write, `dist` in the site's root by default |
| `--base-url=https://example.com` | the address of the static host, used in canonical links, Open Graph tags and `sitemap.xml` instead of `BASE_URI` |
| `--clean` | empties the folder first, so removed pages do not linger |

The command exports:

- the home page and every published page in every language (`/about` becomes `about/index.html`, `/en/about` becomes `en/about/index.html`), including the pages of `#[Paths]` functions
- route files named like a file, such as `feed.xml`, plus `sitemap.xml`, `robots.txt` and `404.html` (from `pages/_404.php`)
- the files of `public/` (not PHP files, dotfiles or `_lapis/`) and the media library under `uploads/`

Before exporting, run `./lapis assets:compile`. The export copies only compiled assets from `public/assets`. Set `ENVIRONMENT=production` if you want `robots.txt` to allow crawling.

The export follows the sitemap. It skips drafts, trashed or expired pages, the editor (`/_lapis/*`) and pages that require sign-in. It also excludes pages protected by `NoIndex` or marked `noindex` or `sitemap_exclude`. For each response other than HTTP 200, the command lists the page and the reason it skipped it.

Choose a separate output directory. The command rejects the site root, its parent directories, site folders such as `pages` or `app`, and paths containing `..`.

> [!WARNING]
> A static site has no server. Forms, search, anything that reads the query string or answers POST requests, and sign-in do not work, so point them at an external service. Pages with a `#[Get]` loader are rendered once, with the data of the moment of the export. Export again after every change.

## When something does not work

| Symptom | Cause | Fix |
|---|---|---|
| The editor gets 403 when saving | no HTTPS, or a proxy strips the `Sec-Fetch-*` headers | HTTPS. Behind a proxy, pass the headers on |
| Error 500 | an error in the code or on the server | the details are in `storage/logs/lapis-*.log` |
| Images show in their original size | no image driver | install `ext-gd` (or `ext-imagick`), then `./lapis media:regenerate` |
| Phone photos appear rotated | no `exif` | `ext-exif`, then upload or replace the images again |
| "The image is too large for this server" on upload | `memory_limit` is too low for the image's megapixels | `memory_limit = 256M` (php.ini or the host's panel), or a smaller image |
| No daily backup is made | cron is not running | `./lapis doctor` shows it, the cron line is above |
| Forgotten password | no e-mail configured, so there is no reset link | on the server: `./lapis user:password` |
