<?php

declare(strict_types=1);

namespace Lapis\Mcp;

/**
 * Execution context passed to every MCP tool handler: transport (`stdio` or
 * `http`), whether write operations are blocked, and the caller's IP address
 * for remote HTTP requests (recorded in the audit log).
 *
 * @api
 */
final readonly class McpContext
{
    /**
     * @param 'stdio'|'http' $transport
     */
    public function __construct(
        public string $transport = 'stdio',
        public bool $readOnly = false,
        public ?string $clientIp = null,
    ) {}

    /**
     * Audit metadata describing how this MCP action arrived.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function auditDetail(array $extra = []): array
    {
        $detail = ['transport' => $this->transport, ...$extra];

        if (null !== $this->clientIp && '' !== $this->clientIp) {
            $detail['ip'] = $this->clientIp;
        }

        return $detail;
    }
}
