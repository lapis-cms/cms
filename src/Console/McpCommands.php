<?php

declare(strict_types=1);

namespace Lapis\Console;

use Lapis\Database\Db;
use Lapis\Mail\MailStatus;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpOAuthStore;
use Lapis\Mcp\McpServer;
use Lapis\Paths;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function bin2hex;
use function file_put_contents;
use function ini_set;
use function is_file;
use function json_encode;
use function random_bytes;
use function rtrim;
use function trim;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const STDIN;
use const STDOUT;

/**
 * Console commands for the built-in Lapis MCP server:
 *
 * - `./lapis mcp [--read-only]` — runs the stdio JSON-RPC 2.0 MCP server
 * - `./lapis mcp:key` — generates a secure API key for remote HTTP MCP (`/_lapis/mcp`)
 * - `./lapis mcp:config [--remote] [--read-only] [--write] [--force]` — prints/writes MCP client config
 */
final readonly class McpCommands
{
    /** Autowired MCP server, OAuth store, database, console, paths, and site base URL. */
    // @mago-expect lint:excessive-parameter-list autowired services for MCP CLI commands.
    public function __construct(
        private McpServer $server,
        private McpOAuthStore $oauth,
        private Db $db,
        private Console $console,
        private Paths $paths,
        private MailStatus $site,
    ) {}

    /**
     * Runs the Lapis MCP server over stdio (newline-delimited JSON-RPC 2.0).
     *
     * @param bool $readOnly disable all mutating tools (safe for audit-only sessions)
     */
    #[ConsoleCommand(name: 'mcp', description: 'Starts the Lapis CMS MCP server over stdio (--read-only disables write tools)')]
    public function serve(bool $readOnly = false): ExitCode
    {
        // Keep STDOUT strictly reserved for JSON-RPC 2.0 frames.
        // @mago-expect lint:no-ini-set stdio JSON-RPC frames must never be interleaved with PHP display_errors output.
        ini_set('display_errors', value: '0');

        $this->server->serve(STDIN, STDOUT, new McpContext(transport: 'stdio', readOnly: $readOnly));

        return ExitCode::SUCCESS;
    }

    /** Revokes all connected AI assistant OAuth tokens and personal MCP keys for a user. */
    #[ConsoleCommand(name: 'mcp:revoke', description: 'Revokes all connected AI assistant (MCP) tokens for a user by e-mail')]
    public function revoke(string $email): ExitCode
    {
        /** @var array{id: int|string, email: string}|null $row */
        $row = $this->db->first('SELECT id, email FROM users WHERE LOWER(email) = LOWER(?)', [trim($email)]);

        if (null === $row) {
            $this->console->error("No user found with e-mail '{$email}'.");

            return ExitCode::ERROR;
        }

        $count = $this->oauth->revokeAllForUser((int) $row['id']);
        $this->console->success("Revoked {$count} MCP token(s) for {$row['email']}.");

        return ExitCode::SUCCESS;
    }

    /** Generates a cryptographically strong key for remote HTTP MCP (`/_lapis/mcp`). */
    #[ConsoleCommand(name: 'mcp:key', description: 'Generates a secure LAPIS_MCP_KEY for remote HTTP MCP access')]
    public function key(): ExitCode
    {
        $key = 'lapis_mcp_' . bin2hex(random_bytes(24));

        $this->console->writeln("LAPIS_MCP_KEY={$key}");
        $this->console->writeln('# Or for a read-only client key:');
        $this->console->writeln("# LAPIS_MCP_READ_KEY={$key}");
        $this->console->writeln("# Then set mcp: true (or mcp: 'read-only') in lapis.config.php.");

        return ExitCode::SUCCESS;
    }

    /**
     * Prints ready-to-use MCP client configuration (local stdio or remote HTTP),
     * and optionally writes `.mcp.json` into the project root.
     *
     * @param bool $remote output remote Streamable HTTP config (https://…/_lapis/mcp) instead of local stdio
     * @param bool $readOnly pass --read-only for stdio config
     * @param bool $write write .mcp.json into the project root
     * @param bool $force overwrite an existing .mcp.json when --write is set
     */
    // @mago-expect lint:no-boolean-flag-parameter CLI flags for mcp:config.
    #[ConsoleCommand(name: 'mcp:config', description: 'Prints MCP client config (--remote for HTTP, --read-only, --write to save .mcp.json)')]
    public function config(bool $remote = false, bool $readOnly = false, bool $write = false, bool $force = false): ExitCode
    {
        $payload = $remote ? $this->remotePayload() : $this->localPayload($readOnly);
        $json = (string) json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

        if ($write) {
            $target = $this->paths->root('.mcp.json');
            $exists = is_file($target);

            if ($exists && ! $force) {
                $this->console->error('.mcp.json already exists. Re-run with --write --force to overwrite.');

                return ExitCode::ERROR;
            }

            file_put_contents($target, $json);
            $this->console->success('.mcp.json written');

            return ExitCode::SUCCESS;
        }

        $this->console->writeln($json);

        return ExitCode::SUCCESS;
    }

    /**
     * Builds the local stdio `.mcp.json` payload.
     *
     * @return array{mcpServers: array{lapis: array{command: string, args: list<string>}}}
     */
    // @mago-expect lint:no-boolean-flag-parameter mirrors --read-only CLI option.
    private function localPayload(bool $readOnly): array
    {
        $args = [$this->paths->root('lapis'), 'mcp'];

        if ($readOnly) {
            $args[] = '--read-only';
        }

        return [
            'mcpServers' => [
                'lapis' => [
                    'command' => 'php',
                    'args' => $args,
                ],
            ],
        ];
    }

    /**
     * Builds the remote Streamable HTTP `.mcp.json` payload for clients/agencies.
     *
     * @return array{mcpServers: array{lapis: array{type: string, url: string, headers: array{Authorization: string}}}}
     */
    private function remotePayload(): array
    {
        $base = rtrim($this->site->baseUri(), characters: '/');
        $url = ('' === $base ? 'https://your-site.example' : $base) . '/_lapis/mcp';

        return [
            'mcpServers' => [
                'lapis' => [
                    'type' => 'http',
                    'url' => $url,
                    'headers' => [
                        'Authorization' => 'Bearer ${LAPIS_MCP_KEY}',
                    ],
                ],
            ],
        ];
    }
}
