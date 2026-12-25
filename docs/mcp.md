---
title: MCP server
description: Connect an AI assistant to your site, choose its permissions and review changes before publishing.
section: Running a site
order: 25
---

# Model Context Protocol (MCP)

Use the **Model Context Protocol (MCP)** to give an AI assistant access to Lapis. The built-in server supports protocol versions `2025-03-26` and `2024-11-05`. You do not need to install additional packages.

Choose the connection that matches where your assistant runs:

1. **Online Streamable HTTP with OAuth 2.1 (`POST /_lapis/mcp`):** for non-technical clients and agencies. Paste one URL into Claude.ai, ChatGPT or Claude Desktop, sign in with your regular Lapis account (including 2FA), and disconnect any time from the editor's **Account** panel.
2. **Local stdio (`./lapis mcp`):** for developers and coding agents working inside the project (Claude Code, Cursor, VS Code, Antigravity).

Review changes in the browser before you publish them. `page_create` creates a draft by default. `block_save_draft` leaves the published block unchanged.

To check who authorised a change, open the **Audit Log**. Lapis records each write as `mcp.<tool>` under the account that granted access.

## Online setup for clients (OAuth 2.1, zero client config)

The remote endpoint is **off by default** (`404 Not Found`). Enable it in `lapis.config.php`:

```php
return new LapisConfig(
    // Full draft/edit access per user role, or 'read-only' to forbid all writes over HTTP:
    mcp: true,
);
```

Make sure `BASE_URI` in `.env` uses `https://` in production. No API keys or extra setup are required for OAuth clients.

If the web server blocks hidden files, route these three exact metadata paths to `public/index.php` for OAuth discovery. Keep the hidden-file rule for all other paths. See the [nginx configuration](deploy.md#nginx).

- `/.well-known/oauth-protected-resource`
- `/.well-known/oauth-protected-resource/_lapis/mcp`
- `/.well-known/oauth-authorization-server`

### How a client connects

1. In **Claude.ai**, **ChatGPT** or **Claude Desktop**, add a custom MCP connector and paste `https://your-site.example/_lapis/mcp` (also copyable from the editor's **Account** panel).
2. The AI app automatically discovers `/.well-known/oauth-protected-resource` and `/.well-known/oauth-authorization-server` and opens your Lapis sign-in screen.
3. The client signs in with their normal Lapis e-mail, password and 2FA code, chooses **Read and edit drafts** or **Read-only**, and clicks **Allow access**.
4. In the editor's **Account** panel under **Connected AI assistants**, the user sees every connected app, its last-used time, and a one-click **Disconnect** button. Admins can also revoke all connections for a user with `./lapis mcp:revoke <email>`.

### Roles and approval workflow

OAuth tokens and personal keys inherit the user's real Lapis role:

- **Editors** can inspect the site, search and edit drafts, manage data and review submissions, but cannot call admin-only tools (`site_doctor`, `settings_save`, `cache_flush`, `audit_log`, `redirect_add`).
- When `requireApproval: true` is enabled in `lapis.config.php`, editors cannot publish pages or blocks through MCP either. Their drafts stay saved for administrator review.
- Disabling an account, changing its password or clicking **Sign out everywhere** revokes its MCP tokens immediately.

### Personal keys and static `.env` keys (optional)

For tools that take a Bearer header instead of OAuth, users can create a named **personal key** (`lapis_pat_…`) directly inside the **Account** panel, or admins can configure static `.env` keys with `./lapis mcp:key`:

- `LAPIS_MCP_KEY`: full access (respects `mcp: 'read-only'` if set).
- `LAPIS_MCP_READ_KEY`: always read-only, even when `mcp: true`.

### Remote security

- **OAuth 2.1 + PKCE (S256):** dynamic client registration (RFC 7591) accepts only `https://` and loopback `http://localhost` redirect URIs. Access tokens expire in 1 hour and refresh tokens rotate on every use. Only SHA-256 hashes are stored in the database.
- **Isolated key scope:** `LAPIS_API_KEY` is rejected with `403 Forbidden`, and session cookies are never accepted on `/_lapis/mcp`.
- **IP allow-list:** inherits `editorAllowedIps` (`EDITOR_ALLOWED_IPS`), just like all `/_lapis/*` routes.
- **DNS rebinding protection:** browser `Origin` headers are rejected unless they match `BASE_URI` or `localhost`.
- **Rate limiting and audit:** failed Bearer attempts are throttled (10 per 5 minutes) and recorded as `mcp.auth_failed`. Authenticated calls are throttled to 120 per minute.

## Local setup (stdio)

Generate a `.mcp.json` in the project root (pass `--force` to overwrite an existing file):

```bash
./lapis mcp:config --write
./lapis mcp:config --write --force
```

Or print the configuration for manual setup (append `--read-only` to disable all mutating tools, or `--remote` for an HTTP template):

```bash
./lapis mcp:config
./lapis mcp:config --read-only
./lapis mcp:config --remote
```

You can also start the stdio JSON-RPC 2.0 server directly:

```bash
./lapis mcp
./lapis mcp --read-only
```

## Built-in tools

Lapis ships with 30 built-in tools:

| Group | Read-only tools | Write tools (audited) |
|---|---|---|
| **Site** | `site_overview`, `site_doctor` (admin), `site_settings`, `audit_log` (admin) | `settings_save` (admin), `cache_flush` (admin) |
| **Pages and blocks** | `pages_list`, `pages_search`, `page_get`, `blocks_pending`, `translations_stale` | `page_create`, `page_update`, `page_duplicate_locale`, `page_trash`, `page_restore`, `block_save_draft`, `block_publish` |
| **Sections, data and forms** | `sections_list`, `data_tables`, `data_query`, `forms_list`, `submissions_list` | `data_create`, `data_update`, `data_delete` |
| **SEO and media** | `seo_overview`, `page_check`, `media_list` | `redirect_add` (admin) |

## Built-in resources and prompts

- **Resources (`resources/read`):** `lapis://site/overview`, `lapis://site/routes`, `lapis://site/sections`, `lapis://site/tables`, `lapis://site/forms`, `lapis://site/doctor`.
- **Prompts (`prompts/get`):** `build-page`, `audit-site`, `translate-missing`.

## Adding custom MCP tools (plugins and site code)

Listen to `Lapis\Events\McpRegistering` to expose your own tools, resources or prompts over both stdio and remote HTTP:

```php
use Lapis\Events\McpRegistering;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpPrompt;
use Lapis\Mcp\McpResource;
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
            destructive: false,
            idempotent: true,
            ability: 'settings',
        ));

        $mcp->resource(new McpResource(
            uri: 'lapis://shop/summary',
            name: 'Shop summary',
            description: 'Current catalog and order counts.',
            reader: fn (): string => json_encode(['orders' => 0], JSON_THROW_ON_ERROR),
            mimeType: 'application/json',
        ));

        $mcp->prompt(new McpPrompt(
            name: 'shop-audit',
            description: 'Reviews open orders and inventory.',
            arguments: [
                ['name' => 'status', 'description' => 'Order status to focus on', 'required' => false],
            ],
            builder: fn (array $args): array => [
                ['role' => 'user', 'content' => ['type' => 'text', 'text' => 'Review pending orders.']],
            ],
        ));
    }
}
```

`McpTool` accepts optional metadata flags that map to MCP tool annotations and Lapis permissions:

- `readOnly` (`true` by default): read-only tools stay available when the server runs in read-only mode.
- `destructive` (`false` by default): marks tools that delete or overwrite live data.
- `idempotent` (`false` by default): marks tools that can be called repeatedly with the same arguments for the same effect.
- `ability` (`null` by default): restricts the tool to users whose role grants that Lapis ability, such as `'settings'`, `'redirects'`, `'log'` or `'users'`.

Every tool handler receives the validated `$args` array and an `McpContext` describing the caller:

- Properties: `$ctx->transport` (`'stdio'` or `'http'`), `$ctx->readOnly`, `$ctx->clientIp`, `$ctx->userId`, `$ctx->userName`, `$ctx->role` (`'admin'`, `'editor'` or `null` for stdio and static keys) and `$ctx->clientName`.
- Helpers: `$ctx->can($ability)` checks role permissions, `$ctx->isEditor()` tells whether the caller is a non-admin editor, and `$ctx->auditDetail($extra)` builds the detail array (including `transport`, `client` and `ip`) for `AuditLog::record()`.

Use `$mcp->resource(new McpResource(...))` to add read-only `resources/read` entries and `$mcp->prompt(new McpPrompt(...))` to add reusable `prompts/get` templates.
