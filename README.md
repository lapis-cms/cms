# Lapis CMS

**Build websites your clients can edit.**

Write your templates in PHP, HTML and CSS. Choose which text and images clients can change directly on the page. You can skip the frontend build step.

[Try the demo](https://demo.lapis-cms.dev) · [Start a project](https://lapis-cms.dev/docs/installation)

Install PHP 8.5 or newer and Composer. Then run:

```bash
composer create-project lapis/app my-site    # a working starter site
```

Lapis is an open-source, self-hosted CMS built on [Tempest PHP](https://tempestphp.com). Files in `pages/` define routes. Clients can edit text and images, preview drafts and restore earlier versions. Start with SQLite or connect to MySQL or PostgreSQL.

[Documentation](https://lapis-cms.dev) · [Changelog](CHANGELOG.md)

## Documentation

The documentation is in [`docs/`](docs). [lapis-cms.dev](https://lapis-cms.dev), a Lapis site of its own ([lapis-cms/site](https://github.com/lapis-cms/site)), renders these files.

- **Getting started:** [Introduction](docs/introduction.md) · [Installation](docs/installation.md) · [Your first website](docs/first-website.md) · [Client handover](docs/client-handover.md)
- **Building a site:** [Routing](docs/routing.md) · [Templates](docs/templates.md) · [Editable content](docs/blocks.md) · [Images and media](docs/images.md) · [Global settings](docs/settings.md) · [Assets and import map](docs/assets.md) · [SEO](docs/seo.md) · [Multilingual sites](docs/multilingual.md) · [Recipes](docs/recipes.md)
- **Data and code:** [Data tables](docs/data.md) · [Forms](docs/forms.md) · [Page functions](docs/page-functions.md) · [Middleware](docs/middleware.md)
- **Extending:** [Plugins](docs/plugins.md)
- **Running a site:** [The editor and users](docs/editor.md) · [Console](docs/console.md) · [MCP server](docs/mcp.md) · [E-mail](docs/email.md) · [Deploying](docs/deploy.md) · [Security](docs/security.md) · [Testing](docs/testing.md)
- **For contributors:** [Tempest workarounds](docs/tempest-workarounds.md) · [API review (v1.0)](docs/api-review.md) · [Releasing](docs/releasing.md)

## Production

Check the [hosting requirements](docs/deploy.md) before deployment. Run these commands from the site directory:

```bash
composer install --no-dev --optimize-autoloader
./lapis setup                 # the first time: .env, SIGNING_KEY, first admin
./lapis deploy                # after every update: assets, uploads link, cache, checks
./lapis doctor                # is it ready to go live
# cron: * * * * * cd /path/to/site && php lapis schedule:run   (daily backup)
```

- `ENVIRONMENT=production` in `.env`: page cache for guests, route cache, no debug page.
- Web server document root: `public/`. HTTPS is required.

## License

MIT, see [LICENSE](LICENSE).
