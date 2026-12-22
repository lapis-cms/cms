<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Audit\AuditLog;
use Lapis\Database\RateLimiter;
use Lapis\LapisConfig;
use Lapis\Mail\MailStatus;
use Lapis\Mcp\McpContext;
use Lapis\Mcp\McpOAuthStore;
use Lapis\Mcp\McpServer;
use Lapis\Routing\ApiKey;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Delete;
use Tempest\Router\Get;
use Tempest\Router\Post;
use Tempest\Router\PreventCrossSiteRequestsMiddleware;

use function explode;
use function in_array;
use function is_string;
use function json_encode;
use function parse_url;
use function strlen;
use function strtolower;
use function Tempest\env;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_HOST;

/**
 * Remote Streamable HTTP MCP endpoint (`POST /_lapis/mcp`, MCP 2025-03-26).
 *
 * Opt-in via `mcp: true` or `mcp: 'read-only'` in `lapis.config.php`.
 * Accepts both:
 *  1. User-bound OAuth 2.1 access tokens & personal connection keys (with real
 *     Lapis user attribution, role permissions, and approval-workflow checks), and
 *  2. Optional static `.env` keys (`LAPIS_MCP_KEY` / `LAPIS_MCP_READ_KEY`) for
 *     scripts and headless tooling.
 *
 * On `401 Unauthorized`, advertises RFC 9728 `resource_metadata` so Claude.ai,
 * ChatGPT, Claude Desktop, and Cursor automatically start the OAuth 2.1 login flow.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods HTTP transport security gates (config flag, origin, OAuth + Bearer auth, rate limit, JSON-RPC dispatch).
final readonly class McpController
{
    /** Max failed Bearer auth attempts per IP per 5 minutes. */
    private const int AUTH_FAIL_LIMIT = 10;

    /** Auth failure window in seconds (5 minutes). */
    private const int AUTH_FAIL_WINDOW = 300;

    /** Max authenticated MCP calls per IP per minute. */
    private const int CALL_LIMIT = 120;

    /** Autowired MCP server, OAuth store, and security dependencies. */
    // @mago-expect lint:excessive-parameter-list autowired CMS services for remote MCP HTTP transport.
    public function __construct(
        private McpServer $server,
        private McpOAuthStore $oauth,
        private LapisConfig $config,
        private RateLimiter $limiter,
        private AuditLog $audit,
        private MailStatus $site,
    ) {}

    /** Handles MCP Streamable HTTP JSON-RPC POST requests. */
    #[Post('/_lapis/mcp', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function handle(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->jsonError('MCP endpoint is disabled.', Status::NOT_FOUND);
        }

        $originAllowed = $this->originAllowed($request);

        if (! $originAllowed) {
            return $this->jsonError('Forbidden origin.', Status::FORBIDDEN);
        }

        $ip = self::clientIp($request);
        $ctx = $this->authenticate($request, $ip);

        if ($ctx instanceof Response) {
            return $ctx;
        }

        $rate = $this->limiter->hit("mcp-call:{$ip}", windowSeconds: 60);

        if ($rate['hits'] > self::CALL_LIMIT) {
            return $this->jsonError('Too many MCP requests.', Status::TOO_MANY_REQUESTS, ['Retry-After' => (string) $rate['retryAfter']]);
        }

        $raw = self::extractRawBody($request);

        if ('' === $raw) {
            return $this->jsonError('Empty JSON-RPC request body.', Status::BAD_REQUEST);
        }

        $reply = $this->server->handleMessage($raw, $ctx);

        if (null === $reply) {
            return $this->finalize(new GenericResponse(status: Status::ACCEPTED, body: ''));
        }

        return $this->finalize(
            new GenericResponse(
                status: Status::OK,
                body: $reply,
                headers: ['Content-Type' => 'application/json; charset=utf-8'],
            ),
        );
    }

    /** Stateless Streamable HTTP does not open unsolicited SSE streams (405 per MCP 2025-03-26 spec). */
    #[Get('/_lapis/mcp')]
    public function get(): Response
    {
        if (false === $this->config->mcp) {
            return $this->jsonError('MCP endpoint is disabled.', Status::NOT_FOUND);
        }

        return $this->jsonError('Use POST /_lapis/mcp for MCP JSON-RPC requests.', Status::METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
    }

    /** Stateless endpoint has no server-side sessions to terminate (405 per MCP spec). */
    #[Delete('/_lapis/mcp', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function delete(): Response
    {
        if (false === $this->config->mcp) {
            return $this->jsonError('MCP endpoint is disabled.', Status::NOT_FOUND);
        }

        return $this->jsonError('Stateless MCP endpoint has no sessions to delete.', Status::METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
    }

    /** Whether at least one valid (>= 16-char) static MCP key is configured in .env. */
    public static function hasConfiguredKey(): bool
    {
        foreach (['LAPIS_MCP_KEY', 'LAPIS_MCP_READ_KEY'] as $envName) {
            foreach (explode(',', (string) env($envName, default: '')) as $key) {
                if (strlen(trim($key)) >= 16) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Authenticates via OAuth 2.1 / personal user token first, then optional static `.env` keys.
     */
    private function authenticate(Request $request, string $ip): McpContext|Response
    {
        $given = ApiKey::given($request);

        if (null !== $given) {
            $oauthUser = $this->oauth->authenticateToken($given);

            if (null !== $oauthUser) {
                $readOnly = 'read-only' === $this->config->mcp || McpOAuthStore::SCOPE_READ === $oauthUser['scope'];
                $role = 'admin' === $oauthUser['role'] ? 'admin' : 'editor';

                return new McpContext(
                    transport: 'http',
                    readOnly: $readOnly,
                    clientIp: $ip,
                    userId: $oauthUser['user_id'],
                    userName: $oauthUser['user_name'],
                    role: $role,
                    clientName: $oauthUser['client_name'],
                );
            }
        }

        $fullOk = new ApiKey('LAPIS_MCP_KEY')->accepts($request);

        if ($fullOk) {
            return new McpContext(transport: 'http', readOnly: 'read-only' === $this->config->mcp, clientIp: $ip, clientName: 'API key');
        }

        $readOk = new ApiKey('LAPIS_MCP_READ_KEY')->accepts($request);

        if ($readOk) {
            return new McpContext(transport: 'http', readOnly: true, clientIp: $ip, clientName: 'Read-only API key');
        }

        $rate = $this->limiter->hit("mcp-auth:{$ip}", self::AUTH_FAIL_WINDOW);

        if ($rate['hits'] > self::AUTH_FAIL_LIMIT) {
            return $this->jsonError('Too many failed MCP authentication attempts.', Status::TOO_MANY_REQUESTS, ['Retry-After' => (string) $rate['retryAfter']]);
        }

        $generalOk = new ApiKey()->accepts($request);

        if ($generalOk) {
            return $this->jsonError('This API key does not have MCP permission. Sign in via OAuth 2.1 or set LAPIS_MCP_KEY.', Status::FORBIDDEN);
        }

        if (null !== $given) {
            $this->audit->recordUnauthenticated('mcp.auth_failed', '/_lapis/mcp', ['ip' => $ip]);
        }

        $issuer = McpOAuthController::issuer($this->site, $request);

        return $this->jsonError(
            null === $given ? 'Authentication required.' : 'Invalid or expired MCP token.',
            Status::UNAUTHORIZED,
            ['WWW-Authenticate' => "Bearer resource_metadata=\"{$issuer}/.well-known/oauth-protected-resource\""],
        );
    }

    /** Guards against DNS rebinding when an HTTP Origin header is supplied. */
    private function originAllowed(Request $request): bool
    {
        $origin = trim((string) $request->headers->get('origin'));

        if ('' === $origin) {
            return true;
        }

        $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));

        if ('' === $originHost) {
            return false;
        }

        if (in_array($originHost, ['localhost', '127.0.0.1', '::1'], strict: true)) {
            return true;
        }

        $baseUri = $this->site->baseUri();
        $baseHost = '' === $baseUri ? '' : strtolower((string) parse_url($baseUri, PHP_URL_HOST));

        return '' !== $baseHost && $originHost === $baseHost;
    }

    /** Extracts the raw JSON payload from `$request->raw` or `$request->body`. */
    private static function extractRawBody(Request $request): string
    {
        if (is_string($request->raw) && '' !== trim($request->raw)) {
            return trim($request->raw);
        }

        if ([] !== $request->body) {
            return (string) json_encode($request->body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return '';
    }

    /** Formats the request IP address as a plain string. */
    private static function clientIp(Request $request): string
    {
        return null === $request->ip ? 'unknown' : (string) $request->ip;
    }

    /**
     * Returns a non-cacheable JSON error response.
     *
     * @param array<string, string> $headers
     */
    private function jsonError(string $message, Status $status, array $headers = []): Response
    {
        $response = new Json(['ok' => false, 'error' => $message], $status);

        foreach ($headers as $name => $value) {
            $response->addHeader($name, $value);
        }

        return $this->finalize($response);
    }

    /** Applies standard MCP & no-cache security headers and marks pass-through. */
    private function finalize(Response $response): Response
    {
        return PassThroughExceptionRenderer::mark(
            $response
                ->addHeader('MCP-Protocol-Version', McpServer::PROTOCOL_VERSION)
                ->addHeader('Cache-Control', 'private, no-store')
                ->addHeader('X-Robots-Tag', 'noindex, nofollow'),
        );
    }
}
