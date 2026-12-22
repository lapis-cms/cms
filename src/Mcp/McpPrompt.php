<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use Closure;

/**
 * Definition of a reusable MCP prompt exposed via `prompts/list` and `prompts/get`.
 *
 * @api
 */
final readonly class McpPrompt
{
    /**
     * @param string $name prompt slug (e.g. `build-page`, `audit-site`)
     * @param string $description short summary shown in MCP clients
     * @param list<array{name: string, description: string, required: bool}> $arguments
     * @param Closure(array<string, string>): list<array{role: 'user'|'assistant', content: array{type: 'text', text: string}}> $builder
     */
    public function __construct(
        public string $name,
        public string $description,
        public array $arguments,
        public Closure $builder,
    ) {}

    /**
     * Serializes the prompt descriptor for MCP `prompts/list`.
     *
     * @return array<string, mixed>
     */
    public function toDescriptor(): array
    {
        $descriptor = [
            'name' => $this->name,
            'description' => $this->description,
        ];

        if ([] !== $this->arguments) {
            $descriptor['arguments'] = $this->arguments;
        }

        return $descriptor;
    }
}
