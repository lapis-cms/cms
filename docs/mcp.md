---
title: MCP server
description: Connect local coding agents over stdio (./lapis mcp) or remote clients over Streamable HTTP (/_lapis/mcp) with scoped Bearer keys and draft-first edits.
section: Running a site
order: 25
---

# Model Context Protocol (MCP)

Lapis ships with a built-in, zero-dependency **Model Context Protocol (MCP)** server (`2025-03-26` / `2024-11-05`) that works in two ways:

1. **Local stdio (`./lapis mcp`):** for developers and coding agents working inside the project (Claude Code, Cursor, VS Code, Antigravity).
2. **Remote Streamable HTTP (`POST /_lapis/mcp`):** for clients, agencies and remote AI tools connecting to a live site over HTTPS with a scoped Bearer key.

Content edits are **draft-first** (`page_create` defaults to `draft` and `block_save_draft` never overwrites published blocks), so a human editor can always review and publish in the browser. Every MCP write is recorded in the **Audit Log** (`mcp.<tool>`).

## Local setup (stdio)

Generate a `.mcp.json` in the project root:

```bash
./lapis mcp:config --write
```

Or print the configuration for manual setup (append `--read-only` to disable all mutating tools):

```bash
./lapis mcp:config
./lapis mcp:config --read-only
```

That runs `php /path/to/site/lapis mcp` over stdio with no extra server process.

## Remote setup (Streamable HTTP for clients and agencies)

The remote endpoint is **off by default** (`404 Not Found`). Enable it in `lapis.config.php`:

```php
return new LapisConfig(
    // Full draft/publish access with LAPIS_MCP_KEY, or 'read-only' to forbid all writes over HTTP:
    mcp: true,
);
```

Generate a 256-bit key and add it to `.env`:

```bash
./lapis mcp:key
```

Two independent keys are supported (comma-separated values allow zero-downtime key rotation):

- `LAPIS_MCP_KEY`: full access (respects `mcp: 'read-only'` in `lapis.config.php` if set).
- `LAPIS_MCP_READ_KEY`: **always read-only**, even when `mcp: true`. Ideal for giving a client read-only AI audit and reporting access while keeping write tools restricted.

Print a ready-to-paste remote MCP client configuration:

```bash
./lapis mcp:config --remote
```

```json
{
    "mcpServers": {
        "lapis": {
            "type": "http",
            "url": "https://example.com/_lapis/mcp",
            "headers": {
                "Authorization": "Bearer ${LAPIS_MCP_KEY}"
            }
        }
    }
}
```

### Remote security

- **Fail-closed:** if `mcp` is enabled without a key of at least 16 characters, `/_lapis/mcp` responds `503 Service Unavailable` (and `./lapis doctor` flags it).
- **Isolated key scope:** `LAPIS_API_KEY` is rejected with `403 Forbidden`, and session cookies are never accepted.
- **IP allow-list:** inherits `editorAllowedIps` (`EDITOR_ALLOWED_IPS`), just like all `/_lapis/*` routes.
- **DNS rebinding protection:** browser `Origin` headers are rejected unless they match `BASE_URI` or `localhost`.
- **Rate limiting and audit:** failed Bearer attempts are throttled (10 per 5 minutes) and recorded as `mcp.auth_failed`. Authenticated calls are throttled to 120 per minute.

## Built-in tools

| Group | Read-only tools | Write tools (audited) |
|---|---|---|
| **Site** | `site_overview`, `site_doctor`, `site_settings`, `audit_log` | `settings_save`, `cache_flush` |
| **Pages and blocks** | `pages_list`, `pages_search`, `page_get`, `blocks_pending`, `translations_stale` | `page_create`, `page_update`, `page_duplicate_locale`, `page_trash`, `page_restore`, `block_save_draft`, `block_publish` |
| **Sections, data and forms** | `sections_list`, `data_tables`, `data_query`, `forms_list`, `submissions_list` | `data_create`, `data_update`, `data_delete` |
| **SEO and media** | `seo_overview`, `page_check`, `media_list` | `redirect_add` |

## Built-in resources and prompts

- **Resources (`resources/read`):** `lapis://site/overview`, `lapis://site/routes`, `lapis://site/sections`, `lapis://site/tables`, `lapis://site/forms`, `lapis://site/doctor`.
- **Prompts (`prompts/get`):** `build-page`, `audit-site`, `translate-missing`.

## Adding custom MCP tools (plugins and site code)

Listen to `Lapis\Events\McpRegistering` to expose your own tools, resources or prompts over both stdio and remote HTTP:

```php
use Lapis\Events\McpRegistering;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpTool;
use Tempest\EventBus\EventHandler;

final readonly class ShopMcpTools
{
    #[EventHandler]
    public function register(McpRegistering $mcp): void
    {
        $mcp->tool(new McpTool(
            name: 'shop_pending_orders',
            description: 'Lists unfulfilled orders.',
            properties: [],
            required: [],
            handler: fn (array $args, McpContext $ctx): array => ['orders' => []],
            readOnly: true,
        ));
    }
}
```
