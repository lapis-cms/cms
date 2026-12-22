<?php

declare(strict_types=1);

namespace Lapis\Events;

use Lapis\Mcp\McpPrompt;
use Lapis\Mcp\McpResource;
use Lapis\Mcp\McpTool;
use Lapis\SiteCodeWasInvalid;

use function array_key_exists;
use function preg_match;

/**
 * Dispatched when the MCP server assembles its tools, resources and prompts.
 * Plugins and site code can listen to expose custom MCP capabilities to local
 * and remote AI agents:
 *
 *   #[EventHandler]
 *   public function onMcp(McpRegistering $event): void
 *   {
 *       $event->tool(new McpTool(name: 'shop_orders', ...));
 *   }
 *
 * @api
 */
final class McpRegistering
{
    /** @var array<string, McpTool> */
    public private(set) array $tools = [];

    /** @var array<string, McpResource> */
    public private(set) array $resources = [];

    /** @var array<string, McpPrompt> */
    public private(set) array $prompts = [];

    /** Registers a custom MCP tool (lowercase letters, digits, underscores, dashes). */
    public function tool(McpTool $tool): void
    {
        $valid = 1 === preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $tool->name);

        if (! $valid) {
            throw new SiteCodeWasInvalid("Invalid MCP tool name '{$tool->name}': use lowercase letters, digits, underscores and dashes.");
        }

        if (array_key_exists($tool->name, $this->tools)) {
            throw new SiteCodeWasInvalid("MCP tool '{$tool->name}' is already registered.");
        }

        $this->tools[$tool->name] = $tool;
    }

    /** Registers a custom MCP resource. */
    public function resource(McpResource $resource): void
    {
        if (array_key_exists($resource->uri, $this->resources)) {
            throw new SiteCodeWasInvalid("MCP resource '{$resource->uri}' is already registered.");
        }

        $this->resources[$resource->uri] = $resource;
    }

    /** Registers a custom MCP prompt. */
    public function prompt(McpPrompt $prompt): void
    {
        $valid = 1 === preg_match('/^[a-z][a-z0-9_-]{1,63}$/', $prompt->name);

        if (! $valid) {
            throw new SiteCodeWasInvalid("Invalid MCP prompt name '{$prompt->name}': use lowercase letters, digits, underscores and dashes.");
        }

        if (array_key_exists($prompt->name, $this->prompts)) {
            throw new SiteCodeWasInvalid("MCP prompt '{$prompt->name}' is already registered.");
        }

        $this->prompts[$prompt->name] = $prompt;
    }
}
