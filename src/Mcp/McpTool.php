<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use Closure;
use stdClass;

/**
 * Definition of a single MCP tool exposed by `./lapis mcp` and `POST /_lapis/mcp`.
 *
 * @api
 */
final readonly class McpTool
{
    /**
     * @param string $name lowercase tool identifier (e.g. `pages_list`, `block_save_draft`)
     * @param string $description concise explanation shown to the AI model
     * @param array<string, mixed> $properties JSON Schema property definitions
     * @param list<string> $required required property names
     * @param Closure $handler executes the tool (accepting 0–2 args: `$args`, `$context`) and returns JSON-serializable data
     * @param bool $readOnly true when the tool never mutates state (allowed in read-only mode)
     * @param bool $destructive true when the tool deletes or overwrites live data
     * @param bool $idempotent true when repeating the call with identical arguments has the same effect
     * @param string|null $ability optional Lapis Role ability required (e.g. 'settings', 'redirects', 'log')
     */
    // @mago-expect lint:excessive-parameter-list MCP tool metadata maps 1:1 to MCP ToolAnnotations.
    public function __construct(
        public string $name,
        public string $description,
        public array $properties,
        public array $required,
        public Closure $handler,
        public bool $readOnly = true,
        public bool $destructive = false,
        public bool $idempotent = false,
        public ?string $ability = null,
    ) {}

    /**
     * Serializes the tool for MCP `tools/list`.
     *
     * @return array<string, mixed>
     */
    public function toSchema(): array
    {
        $schema = [
            'type' => 'object',
            'properties' => [] === $this->properties ? new stdClass() : $this->properties,
            'additionalProperties' => false,
        ];

        if ([] !== $this->required) {
            $schema['required'] = $this->required;
        }

        return [
            'name' => $this->name,
            'description' => $this->description,
            'inputSchema' => $schema,
            'annotations' => [
                'readOnlyHint' => $this->readOnly,
                'destructiveHint' => $this->destructive,
                'idempotentHint' => $this->idempotent,
                'openWorldHint' => false,
            ],
        ];
    }
}
