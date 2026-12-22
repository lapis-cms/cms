<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use Closure;

/**
 * Definition of a read-only MCP resource exposed via `resources/list` and `resources/read`.
 *
 * @api
 */
final readonly class McpResource
{
    /**
     * @param string $uri resource URI (e.g. `lapis://site/overview`)
     * @param string $name human-readable title
     * @param string $description what this resource contains
     * @param Closure(): string $reader returns the resource contents
     * @param string $mimeType MIME type of the returned text
     */
    public function __construct(
        public string $uri,
        public string $name,
        public string $description,
        public Closure $reader,
        public string $mimeType = 'application/json',
    ) {}

    /**
     * Serializes the resource metadata for MCP `resources/list`.
     *
     * @return array{uri: string, name: string, description: string, mimeType: string}
     */
    public function toDescriptor(): array
    {
        return [
            'uri' => $this->uri,
            'name' => $this->name,
            'description' => $this->description,
            'mimeType' => $this->mimeType,
        ];
    }
}
