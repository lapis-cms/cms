<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Audit\AuditLog;
use Lapis\Database\RateLimiter;
use Lapis\LapisConfig;
use Lapis\Mail\MailStatus;
use Lapis\Mcp\McpContext;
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
 * Requires a Bearer / X-Api-Key matching `LAPIS_MCP_KEY` (full access unless
 * `mcp: 'read-only'`) or `LAPIS_MCP_READ_KEY` (always read-only). Protects
 * against DNS rebinding (Origin check), brute-force auth (RateLimiter), and
 * logs failed authentication attempts in AuditLog.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods HTTP transport security gates (config flag, origin, key scopes, rate limit, JSON-RPC dispatch).
final readonly class McpController
{
    /** Max failed Bearer auth attempts per IP per 5 minutes. */
    private const int AUTH_FAIL_LIMIT = 10;

    /** Auth failure window in seconds (5 minutes). */
    private const int AUTH_FAIL_WINDOW = 300;

    /** Max authenticated MCP calls per IP per minute. */
    private const int CALL_LIMIT = 120;

    /** Autowired MCP server and security dependencies. */
    public function __construct(
        private McpServer $server,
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
        $auth = $this->authenticate($request, $ip);

        if ($auth instanceof Response) {
            return $auth;
        }

        $rate = $this->limiter->hit("mcp-call:{$ip}", windowSeconds: 60);

        if ($rate['hits'] > self::CALL_LIMIT) {
            return $this->jsonError('Too many MCP requests.', Status::TOO_MANY_REQUESTS, ['Retry-After' => (string) $rate['retryAfter']]);
        }

        $raw = self::extractRawBody($request);

        if ('' === $raw) {
            return $this->jsonError('Empty JSON-RPC request body.', Status::BAD_REQUEST);
        }

        $ctx = new McpContext(transport: 'http', readOnly: $auth['readOnly'], clientIp: $ip);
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

    /** Whether at least one valid (>= 16-char) MCP key is configured in .env. */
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
     * Authenticates the caller via `LAPIS_MCP_KEY` (full unless `mcp: 'read-only'`)
     * or `LAPIS_MCP_READ_KEY` (always read-only).
     *
     * @return array{readOnly: bool}|Response
     */
    private function authenticate(Request $request, string $ip): array|Response
    {
        $configured = self::hasConfiguredKey();

        if (! $configured) {
            return $this->jsonError('MCP endpoint is not configured: set LAPIS_MCP_KEY or LAPIS_MCP_READ_KEY (>= 16 chars) in .env.', Status::SERVICE_UNAVAILABLE);
        }

        $fullOk = new ApiKey('LAPIS_MCP_KEY')->accepts($request);

        if ($fullOk) {
            return ['readOnly' => 'read-only' === $this->config->mcp];
        }

        $readOk = new ApiKey('LAPIS_MCP_READ_KEY')->accepts($request);

        if ($readOk) {
            return ['readOnly' => true];
        }

        $rate = $this->limiter->hit("mcp-auth:{$ip}", self::AUTH_FAIL_WINDOW);

        if ($rate['hits'] > self::AUTH_FAIL_LIMIT) {
            return $this->jsonError('Too many failed MCP authentication attempts.', Status::TOO_MANY_REQUESTS, ['Retry-After' => (string) $rate['retryAfter']]);
        }

        $generalOk = new ApiKey()->accepts($request);

        if ($generalOk) {
            return $this->jsonError('This API key does not have MCP permission. Set LAPIS_MCP_KEY or LAPIS_MCP_READ_KEY.', Status::FORBIDDEN);
        }

        $given = ApiKey::given($request);

        if (null !== $given) {
            $this->audit->recordUnauthenticated('mcp.auth_failed', '/_lapis/mcp', ['ip' => $ip]);
        }

        return $this->jsonError(
            null === $given ? 'Authentication required.' : 'Invalid MCP API key.',
            Status::UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer'],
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
