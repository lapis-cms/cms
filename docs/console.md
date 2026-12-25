---
title: Console
description: Run commands to set up a site, manage accounts, back up content and deploy updates.
section: Running a site
order: 20
---

# Console

Open a terminal in your site's root folder. Run `./lapis` without arguments to list the commands available on this site. The list includes commands from Lapis, your `app/` folder and installed plugins:

```bash
./lapis
```

## Commands

`setup` prompts for the first **admin** account when the database has no users. In a noninteractive shell it skips account creation. Run `./lapis user:create` later from a terminal. Every `user:create` defaults to `admin`, so pass `--role=editor` for an editor.

These are the commands Lapis ships, by topic:

| Topic | Commands |
|---|---|
| Setting up | `setup`, `routes`, `cache:clear`, `plugins` |
| Pages | `pages:prune-trash [--days=30]` |
| Users | `user:create [--role=admin\|editor]`, `user:password`, `user:list`, `user:role <email> <role>`, `user:disable <email>`, `user:sign-out <email>`, `user:enable <email>`, `user:reset-2fa <email>`, `log:export [--format=csv\|json] [--output=path] [--action=…] [--from=YYYY-MM-DD] [--to=YYYY-MM-DD]`, `log:prune` |
| Assets | `importmap:require`, `importmap:remove`, `importmap:install`, `importmap:list`, `assets:compile`, `assets:clear`, `storage:link` |
| Backups | `backup [--name=…] [--uploads=false] [--offsite=false]`, `backup:daily`, `backup:list`, `backup:push <name>`, `backup:restore <name> [--force]`, `pull [url] [--key=…] [--uploads=false] [--force] [--no-backup]` |
| Maintenance | `down [--message=…] [--retry=600]`, `up` |
| Media | `media:stats`, `media:prune [--orphans]`, `media:regenerate`, `media:clean-svg [--dry-run]` |
| Going live | `deploy`, `doctor`, `publish:scheduled`, `export [--output=dist] [--base-url=…] [--clean]` |
| Data and forms | `data:status`, `data:migrate [--force]`, `data:export <table> [--output=…]`, `data:import <table> <file> [--dry-run]`, `make:table <name>`, `make:form <name>`, `make:page <path>`, `make:block <name>`, `make:plugin <name>`, `forms:prune`, `gdpr:find <email>`, `gdpr:export <email> [--format=json\|csv] [--output=path]`, `gdpr:delete <email> [--force]` |
| Webhooks | `webhooks:process [--limit=50]`, `webhooks:list [--status=pending\|failed\|delivered]`, `webhooks:retry [id]`, `webhooks:prune [--days=30]` |
| Migrations | `migrate:status`, `migrate:up`, `migrate:validate`, `migrate:rehash` |
| MCP | `mcp [--read-only]`, `mcp:config [--remote] [--read-only] [--write] [--force]`, `mcp:key`, `mcp:revoke <email>` |
| Coding agents | `skill:install [--force]` |

`backup --uploads=false` writes a standalone `.sqlite` or `.json` file. See [Backups](deploy.md#backups) for restore behavior and what to save separately.

Set up [cron](deploy.md) to run `schedule:run` every minute. The scheduler checks which tasks are due:

- Daily backups.
- Scheduled publication and expiry (`publish:scheduled`).
- [Webhook deliveries and retries](plugins.md#outgoing-webhooks) (`webhooks:process`).
- Cleanup of logs, submissions, deleted pages and old webhook entries (`log:prune`, `forms:prune`, `pages:prune-trash`, `webhooks:prune`).

To save the public site as static files, use [the `export` command](deploy.md#static-export).

## Doctor and update checks

`./lapis doctor` verifies the PHP runtime, extensions, storage permissions, compiled assets, backups and the scheduler. It also checks Packagist for newer stable releases of `lapis/cms` and any security advisories affecting the installed version.

The Packagist response is cached for 24 hours in `storage/cache/update-check.json`, so repeated runs do not hit the network. If the server is offline or Packagist cannot be reached, `doctor` notes that updates could not be checked and continues without failing. Set `LAPIS_UPDATE_CHECK=0` in `.env` to disable update checks completely.

## Migrations

Lapis, plugins and your site's `app/` folder use Tempest migrations to update database tables. New migrations run automatically on the next request.

| Command | When to use it |
|---|---|
| `migrate:status` | Check which migrations have run. |
| `migrate:up` | Run pending migrations now, for example during deployment. |
| `migrate:validate` | Check whether a migration file changed after it ran. |
| `migrate:rehash` | Accept the current files and remove records for deleted migrations. |

For tables defined in `data/*.php`, use `data:status` and `data:migrate` instead.

## Tempest's commands

Tempest's own commands are kept apart, so the overview stays short. `./lapis tempest` lists them, and `./lapis tempest <command> …` runs one with all its arguments:

```bash
./lapis tempest migrate:down
```

They also run by their own names (`./lapis migrate:down`), and `./lapis --all` lists everything at once. `migrate:down` stays here on purpose: it rolls back every migration that has a `down`, the plugins' tables included. `migrate:fresh` is not there at all, as it would drop Lapis's content too.

## Coding agents

`./lapis skill:install` writes a skill for coding agents into `.agents/skills/lapis/SKILL.md`. This is the folder shared by the agents that follow the open [Agent Skills](https://agentskills.io) format. The skill tells an agent how a site is built, which page of this documentation answers what, and the pitfalls no file shows.

The skill points to `vendor/lapis/cms/docs/`, so an agent always reads the documentation of the installed version. An agent that only reads its own folder gets a copy there, when the project has that folder (today, `.claude/`). The starter site runs the command on `composer create-project`.

After updating Lapis, `./lapis skill:install --force` replaces the skill with the new version's. Keep the site's own notes for agents in `AGENTS.md`, not in the skill.

> [!TIP]
> The documentation site serves the same pages for language models: [lapis-cms.dev/llms.txt](https://lapis-cms.dev/llms.txt) is an index, `/llms-full.txt` holds everything in one file, and every page is also available as Markdown, such as `/docs/routing.md`.
