# Lapis CMS

A CMS with file-based routing and in-place (inline) editing, built on [Tempest PHP](https://tempestphp.com). The files in `pages/` are the routes, and editors sign in and change the text and images right on the pages, with drafts, history and a floating toolbar instead of an admin area. SQLite (or MySQL, PostgreSQL), an import map instead of a JavaScript build, and plain PHP hosting.

```bash
composer create-project lapis/app my-site    # a working starter site
```

[Documentation](https://lapis-cms.dev) · [Demo](https://demo.lapis-cms.dev) · [Changelog](CHANGELOG.md)

## Documentation

The documentation is in [`docs/`](docs). [lapis-cms.dev](https://lapis-cms.dev), a Lapis site of its own ([lapis-cms/site](https://github.com/lapis-cms/site)), renders these files.

- **Getting started:** [Introduction](docs/introduction.md) · [Installation](docs/installation.md)
- **Building a site:** [Routing](docs/routing.md) · [Templates](docs/templates.md) · [Editable content](docs/blocks.md) · [Images and media](docs/images.md) · [Global settings](docs/settings.md) · [Assets and import map](docs/assets.md) · [SEO](docs/seo.md)
- **Data and code:** [Data tables](docs/data.md) · [Forms](docs/forms.md) · [Page functions](docs/page-functions.md) · [Middleware](docs/middleware.md)
- **Extending:** [Plugins](docs/plugins.md)
- **Running a site:** [The editor and users](docs/editor.md) · [Console](docs/console.md) · [E-mail](docs/email.md) · [Deploying](docs/deploy.md) · [Security](docs/security.md) · [Testing](docs/testing.md)
- **For contributors:** [Tempest workarounds](docs/tempest-workarounds.md) · [API review (v1.0)](docs/api-review.md) · [Releasing](docs/releasing.md)

## Production

The full guide (hosting requirements, nginx and Apache, cron, backups, troubleshooting): [docs/deploy.md](docs/deploy.md). In short:

```bash
composer install --no-dev --optimize-autoloader
./lapis setup                 # the first time: .env, SIGNING_KEY, first editor
./lapis deploy                # after every update: assets, uploads link, cache, checks
./lapis doctor                # is it ready to go live
# cron: * * * * * cd /path/to/site && php lapis schedule:run   (daily backup)
```

- `ENVIRONMENT=production` in `.env`: page cache for guests, route cache, no debug page.
- Web server document root: `public/`. HTTPS is required.

## License

MIT, see [LICENSE](LICENSE).
