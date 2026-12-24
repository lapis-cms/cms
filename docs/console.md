---
title: Console
description: ./lapis is the console of a Lapis site. It sets the site up, manages users, assets, backups and data, deploys, and installs the skill for coding agents.
section: Running a site
order: 20
---

# Console

Every Lapis site has a console, `./lapis`, in its root folder. Run it without arguments to see every command of Lapis, of the site's own `app/` folder and of the installed plugins:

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

Cron runs `schedule:run` every minute, which in turn runs the daily backup, the scheduled publishing and page expiry (`publish:scheduled`), the [webhook](plugins.md#outgoing-webhooks) deliveries and retries (`webhooks:process`) and the cleanups (`log:prune`, `forms:prune`, `pages:prune-trash`, `webhooks:prune`). See [Deploying](deploy.md). `export` writes the public site as static files, see [Static export](deploy.md#static-export).

## Doctor and update checks

`./lapis doctor` verifies the PHP runtime, extensions, storage permissions, compiled assets, backups and the scheduler. It also checks Packagist for newer stable releases of `lapis/cms` and any security advisories affecting the installed version.

The Packagist response is cached for 24 hours in `storage/cache/update-check.json`, so repeated runs do not hit the network. If the server is offline or Packagist cannot be reached, `doctor` notes that updates could not be checked and continues without failing. Set `LAPIS_UPDATE_CHECK=0` in `.env` to disable update checks completely.

## Migrations

Lapis's own tables, the plugins' and the site's (`app/`) all come from Tempest migrations, and new ones run by themselves on the next request. `migrate:status` lists them and whether each has run, `migrate:up` runs the new ones now (in a deploy script, for example), `migrate:validate` checks that none was changed after it ran, and `migrate:rehash` accepts the current files (and forgets the records of removed ones). The tables of `data/*.php` follow their definitions instead (`data:status`, `data:migrate`).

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
