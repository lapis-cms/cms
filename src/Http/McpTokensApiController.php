<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\LapisConfig;
use Lapis\Mail\MailStatus;
use Lapis\Mcp\McpOAuthStore;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function is_int;
use function is_numeric;
use function is_string;
use function trim;

/**
 * Editor API for the signed-in user's Connected AI Assistants section inside
 * the Account panel: view MCP endpoint URL, list connected OAuth apps &
 * personal keys, create a personal key, or disconnect/revoke access.
 */
// @mago-expect lint:cyclomatic-complexity Account panel MCP token CRUD endpoints (index, create, revoke).
final readonly class McpTokensApiController
{
    /** Autowired editor API guard, auth, OAuth store, config, and audit log. */
    // @mago-expect lint:excessive-parameter-list autowired CMS services for Account panel MCP token endpoints.
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private McpOAuthStore $store,
        private LapisConfig $config,
        private MailStatus $site,
        private AuditLog $audit,
    ) {}

    /** Lists the signed-in user's connected AI assistants and MCP endpoint status. */
    #[Get('/_lapis/api/mcp/tokens')]
    public function index(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $user = $this->auth->user();

        if (null === $user) {
            return EditorApi::error('Not signed in.', Status::UNAUTHORIZED);
        }

        $enabled = false !== $this->config->mcp;
        $issuer = McpOAuthController::issuer($this->site, $request);

        return new Json([
            'enabled' => $enabled,
            'mode' => 'read-only' === $this->config->mcp ? 'read-only' : 'full',
            'endpoint' => "{$issuer}/_lapis/mcp",
            'tokens' => $enabled ? $this->store->listForUser($user['id']) : [],
        ]);
    }

    /** Creates a personal connection key for the signed-in user (token returned once). */
    #[Post('/_lapis/api/mcp/tokens')]
    public function create(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        if (false === $this->config->mcp) {
            return EditorApi::error('MCP is disabled.', Status::NOT_FOUND);
        }

        $user = $this->auth->user();

        if (null === $user) {
            return EditorApi::error('Not signed in.', Status::UNAUTHORIZED);
        }

        $name = is_string($request->body['name'] ?? null) ? trim($request->body['name']) : '';

        if ('' === $name) {
            return EditorApi::error('Please give this key a name.');
        }

        $readOnly = 'read-only' === $this->config->mcp || EditorApi::flag($request, 'read_only', default: false);
        $scope = $readOnly ? McpOAuthStore::SCOPE_READ : McpOAuthStore::SCOPE_FULL;
        $created = $this->store->createPersonalToken($user['id'], $name, $scope);

        $this->audit->record('mcp.token_created', $created['client_name'], detail: ['scope' => $scope], userId: $user['id']);

        return new Json($created, Status::CREATED);
    }

    /** Revokes one connected AI assistant or personal key owned by the signed-in user. */
    #[Post('/_lapis/api/mcp/tokens/revoke')]
    public function revoke(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $user = $this->auth->user();

        if (null === $user) {
            return EditorApi::error('Not signed in.', Status::UNAUTHORIZED);
        }

        /** @var mixed $rawId */
        $rawId = $request->body['id'] ?? null;
        $id = is_int($rawId) || is_numeric($rawId) ? (int) $rawId : 0;

        if ($id <= 0) {
            return EditorApi::error('Invalid token id.');
        }

        $revoked = $this->store->revoke($id, $user['id']);

        if (! $revoked) {
            return EditorApi::error('Token not found.', Status::NOT_FOUND);
        }

        $this->audit->record('mcp.token_revoked', "#{$id}", detail: ['token_id' => $id], userId: $user['id']);

        return new Json(['ok' => true, 'revoked_id' => $id]);
    }
}
