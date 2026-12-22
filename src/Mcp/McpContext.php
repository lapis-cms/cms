<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use Lapis\Auth\Role;

/**
 * Execution context passed to every MCP tool handler: transport (`stdio` or
 * `http`), whether write operations are blocked, optional authenticated Lapis
 * user identity/role (for OAuth 2.1 and personal tokens), and caller IP.
 *
 * @api
 */
final readonly class McpContext
{
    /**
     * @param 'stdio'|'http' $transport
     * @param 'admin'|'editor'|null $role Lapis user role when authenticated as a user (null = full CLI / static key)
     */
    // @mago-expect lint:excessive-parameter-list carries transport, scope, and authenticated user identity.
    public function __construct(
        public string $transport = 'stdio',
        public bool $readOnly = false,
        public ?string $clientIp = null,
        public ?int $userId = null,
        public ?string $userName = null,
        public ?string $role = null,
        public ?string $clientName = null,
    ) {}

    /**
     * Whether this context is allowed to use an ability (e.g. 'settings', 'redirects', 'log').
     *
     * @mutation-free
     */
    public function can(string $ability): bool
    {
        if (null === $this->role) {
            return true;
        }

        $role = Role::tryFrom($this->role);

        return null !== $role && $role->can($ability);
    }

    /**
     * Whether this context represents a non-admin Editor user.
     *
     * @mutation-free
     */
    public function isEditor(): bool
    {
        return Role::Editor->value === $this->role;
    }

    /**
     * Audit metadata describing how this MCP action arrived.
     *
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    public function auditDetail(array $extra = []): array
    {
        $detail = ['transport' => $this->transport, ...$extra];

        if (null !== $this->clientName && '' !== $this->clientName) {
            $detail['client'] = $this->clientName;
        }

        if (null !== $this->clientIp && '' !== $this->clientIp) {
            $detail['ip'] = $this->clientIp;
        }

        return $detail;
    }
}
