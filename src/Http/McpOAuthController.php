<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Database\RateLimiter;
use Lapis\LapisConfig;
use Lapis\Mail\MailStatus;
use Lapis\Mcp\McpOAuthStore;
use Lapis\Paths;
use Lapis\View\EditorInjector;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;
use Tempest\Router\PreventCrossSiteRequestsMiddleware;
use Tempest\View\GenericView;
use Tempest\View\ViewRenderer;

use function array_values;
use function http_build_query;
use function in_array;
use function is_array;
use function is_string;
use function rawurlencode;
use function rtrim;
use function str_contains;
use function trim;

/**
 * OAuth 2.1 + PKCE (S256) + Dynamic Client Registration (RFC 7591) +
 * Protected Resource Metadata (RFC 9728) for non-technical clients connecting
 * Claude.ai, ChatGPT, Claude Desktop, or Cursor to `/_lapis/mcp` with their
 * own Lapis account (including 2FA and role permissions).
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods,halstead OAuth 2.1 discovery, dynamic registration, authorize consent, and token exchange endpoints.
final readonly class McpOAuthController
{
    /** Max dynamic client registrations per IP per hour. */
    private const int REGISTER_LIMIT = 20;

    /** Max token endpoint requests per IP per 5 minutes. */
    private const int TOKEN_LIMIT = 60;

    /** Autowired OAuth store, authentication, config, renderer, and security services. */
    // @mago-expect lint:excessive-parameter-list autowired CMS services for OAuth 2.1 endpoints.
    public function __construct(
        private McpOAuthStore $store,
        private Auth $auth,
        private LapisConfig $config,
        private MailStatus $site,
        private Paths $paths,
        private ViewRenderer $renderer,
        private RateLimiter $limiter,
        private AuditLog $audit,
    ) {}

    /** RFC 9728 Protected Resource Metadata (root well-known URL). */
    #[Get('/.well-known/oauth-protected-resource')]
    public function protectedResource(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        return $this->protectedResourcePayload($request);
    }

    /** RFC 9728 Protected Resource Metadata (path-scoped MCP discovery URL). */
    #[Get('/.well-known/oauth-protected-resource/_lapis/mcp')]
    public function protectedResourceScoped(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        return $this->protectedResourcePayload($request);
    }

    /** RFC 8414 OAuth 2.1 Authorization Server Metadata. */
    #[Get('/.well-known/oauth-authorization-server')]
    public function authorizationServer(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        $issuer = self::issuer($this->site, $request);
        $scopes = 'read-only' === $this->config->mcp ? [McpOAuthStore::SCOPE_READ] : [McpOAuthStore::SCOPE_READ, McpOAuthStore::SCOPE_FULL];

        return $this->json([
            'issuer' => $issuer,
            'authorization_endpoint' => "{$issuer}/_lapis/oauth/authorize",
            'token_endpoint' => "{$issuer}/_lapis/oauth/token",
            'registration_endpoint' => "{$issuer}/_lapis/oauth/register",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => $scopes,
        ]);
    }

    /** RFC 7591 Dynamic Client Registration (public PKCE clients like Claude.ai / ChatGPT). */
    #[Post('/_lapis/oauth/register', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function register(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        $ip = null === $request->ip ? 'unknown' : (string) $request->ip;
        $rate = $this->limiter->hit("mcp-reg:{$ip}", windowSeconds: 3600);

        if ($rate['hits'] > self::REGISTER_LIMIT) {
            return $this->json(['error' => 'too_many_requests', 'error_description' => 'Too many client registrations.'], Status::TOO_MANY_REQUESTS);
        }

        $clientName = is_string($request->body['client_name'] ?? null) ? $request->body['client_name'] : 'AI Assistant';
        /** @var mixed $rawUris */
        $rawUris = $request->body['redirect_uris'] ?? null;

        if (! is_array($rawUris)) {
            return $this->json(['error' => 'invalid_client_metadata', 'error_description' => 'redirect_uris must be a JSON array.'], Status::BAD_REQUEST);
        }

        try {
            $registered = $this->store->registerClient($clientName, array_values($rawUris));
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => 'invalid_redirect_uri', 'error_description' => $e->getMessage()], Status::BAD_REQUEST);
        }

        return $this->json($registered, Status::CREATED);
    }

    /** OAuth 2.1 authorization screen: redirects to Lapis login (with 2FA) if needed, then shows consent card. */
    #[Get('/_lapis/oauth/authorize')]
    public function authorizeForm(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        $validated = $this->validateAuthorizeQuery($request);

        if ($validated instanceof Response) {
            return $validated;
        }

        $user = $this->auth->user();

        if (null === $user) {
            $returnTo = '/_lapis/oauth/authorize?' . http_build_query($validated['query']);

            return new Redirect(EditorInjector::PREFIX . '/login?redirect=' . rawurlencode($returnTo));
        }

        return $this->consentView($validated, $user);
    }

    /** Handles the user's Allow / Deny decision on the consent screen (CSRF-protected). */
    #[Post('/_lapis/oauth/authorize')]
    public function authorizeDecision(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        $user = $this->auth->user();

        if (null === $user) {
            return new Redirect(EditorInjector::PREFIX . '/login');
        }

        $csrf = is_string($request->body['csrf'] ?? null) ? $request->body['csrf'] : '';
        $validCsrf = $this->auth->verifyToken($csrf);

        if (! $validCsrf) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'Invalid CSRF token.'], Status::FORBIDDEN);
        }

        $validated = $this->validateAuthorizeParams($request->body);

        if ($validated instanceof Response) {
            return $validated;
        }

        $decision = is_string($request->body['decision'] ?? null) ? $request->body['decision'] : 'deny';
        $state = $validated['state'];

        if ('allow' !== $decision) {
            $params = ['error' => 'access_denied', 'error_description' => 'The user denied access.'];

            if ('' !== $state) {
                $params['state'] = $state;
            }

            return new Redirect(self::appendQuery($validated['redirect_uri'], $params));
        }

        $requestedScope = is_string($request->body['scope'] ?? null) ? $request->body['scope'] : $validated['scope'];
        $grantedScope = 'read-only' === $this->config->mcp ? McpOAuthStore::SCOPE_READ : McpOAuthStore::normalizeScope($requestedScope);

        try {
            $code = $this->store->issueAuthCode(
                $validated['client']['client_id'],
                $user['id'],
                $validated['redirect_uri'],
                $validated['code_challenge'],
                $grantedScope,
                $validated['resource'],
            );
        } catch (InvalidArgumentException $e) {
            return $this->json(['error' => 'invalid_request', 'error_description' => $e->getMessage()], Status::BAD_REQUEST);
        }

        $this->audit->record(
            'mcp.oauth_authorized',
            $validated['client']['client_name'],
            detail: ['client_id' => $validated['client']['client_id'], 'scope' => $grantedScope],
            userId: $user['id'],
        );

        $redirectParams = ['code' => $code];

        if ('' !== $state) {
            $redirectParams['state'] = $state;
        }

        return new Redirect(self::appendQuery($validated['redirect_uri'], $redirectParams));
    }

    /** OAuth 2.1 Token Endpoint: exchanges PKCE code or rotates refresh_token. */
    #[Post('/_lapis/oauth/token', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function token(Request $request): Response
    {
        if (false === $this->config->mcp) {
            return $this->json(['error' => 'not_found'], Status::NOT_FOUND);
        }

        $ip = null === $request->ip ? 'unknown' : (string) $request->ip;
        $rate = $this->limiter->hit("mcp-token:{$ip}", windowSeconds: 300);

        if ($rate['hits'] > self::TOKEN_LIMIT) {
            return $this->json(['error' => 'too_many_requests', 'error_description' => 'Too many token requests.'], Status::TOO_MANY_REQUESTS);
        }

        $grant = is_string($request->body['grant_type'] ?? null) ? trim($request->body['grant_type']) : '';
        $clientId = is_string($request->body['client_id'] ?? null) ? trim($request->body['client_id']) : '';

        if ('authorization_code' === $grant) {
            $code = is_string($request->body['code'] ?? null) ? $request->body['code'] : '';
            $redirectUri = is_string($request->body['redirect_uri'] ?? null) ? trim($request->body['redirect_uri']) : '';
            $verifier = is_string($request->body['code_verifier'] ?? null) ? $request->body['code_verifier'] : '';

            try {
                $issued = $this->store->exchangeCode($code, $clientId, $redirectUri, $verifier);
            } catch (InvalidArgumentException $e) {
                return $this->json(['error' => 'invalid_grant', 'error_description' => $e->getMessage()], Status::BAD_REQUEST);
            }

            return $this->json([
                'access_token' => $issued['access_token'],
                'token_type' => $issued['token_type'],
                'expires_in' => $issued['expires_in'],
                'refresh_token' => $issued['refresh_token'],
                'scope' => $issued['scope'],
            ]);
        }

        if ('refresh_token' === $grant) {
            $refreshToken = is_string($request->body['refresh_token'] ?? null) ? $request->body['refresh_token'] : '';

            try {
                $issued = $this->store->refresh($refreshToken, $clientId);
            } catch (InvalidArgumentException $e) {
                return $this->json(['error' => 'invalid_grant', 'error_description' => $e->getMessage()], Status::BAD_REQUEST);
            }

            return $this->json($issued);
        }

        return $this->json(['error' => 'unsupported_grant_type', 'error_description' => 'Use authorization_code or refresh_token.'], Status::BAD_REQUEST);
    }

    /** Resolves the public issuer base URL from BASE_URI (preferred) or the request host. */
    public static function issuer(MailStatus $site, Request $request): string
    {
        $configured = rtrim($site->baseUri(), characters: '/');

        if ('' !== $configured) {
            return $configured;
        }

        $host = trim((string) $request->headers->get('host'));
        $host = '' === $host ? 'localhost' : $host;
        $forwardedProto = trim((string) $request->headers->get('x-forwarded-proto'));
        $proto = 'https' === $forwardedProto ? 'https' : 'http';

        return "{$proto}://{$host}";
    }

    /** Builds the RFC 9728 Protected Resource Metadata JSON response. */
    private function protectedResourcePayload(Request $request): Response
    {
        $issuer = self::issuer($this->site, $request);
        $scopes = 'read-only' === $this->config->mcp ? [McpOAuthStore::SCOPE_READ] : [McpOAuthStore::SCOPE_READ, McpOAuthStore::SCOPE_FULL];

        return $this->json([
            'resource' => "{$issuer}/_lapis/mcp",
            'authorization_servers' => [$issuer],
            'scopes_supported' => $scopes,
            'bearer_methods_supported' => ['header'],
        ]);
    }

    /**
     * Validates GET /_lapis/oauth/authorize query params.
     *
     * @return array{client: array{client_id: string, client_name: string, redirect_uris: list<string>}, redirect_uri: string, code_challenge: string, scope: string, state: string, resource: ?string, query: array<string, string>}|Response
     */
    private function validateAuthorizeQuery(Request $request): array|Response
    {
        return $this->validateAuthorizeParams($request->query);
    }

    /**
     * Validates OAuth 2.1 authorization request parameters (PKCE S256 required, exact redirect_uri match).
     *
     * @param array<array-key, mixed> $source
     * @return array{client: array{client_id: string, client_name: string, redirect_uris: list<string>}, redirect_uri: string, code_challenge: string, scope: string, state: string, resource: ?string, query: array<string, string>}|Response
     */
    private function validateAuthorizeParams(array $source): array|Response
    {
        $responseType = is_string($source['response_type'] ?? null) ? trim($source['response_type']) : '';
        $clientId = is_string($source['client_id'] ?? null) ? trim($source['client_id']) : '';
        $redirectUri = is_string($source['redirect_uri'] ?? null) ? trim($source['redirect_uri']) : '';
        $challenge = is_string($source['code_challenge'] ?? null) ? trim($source['code_challenge']) : '';
        $method = is_string($source['code_challenge_method'] ?? null) ? trim($source['code_challenge_method']) : '';
        $scope = is_string($source['scope'] ?? null) ? trim($source['scope']) : McpOAuthStore::SCOPE_FULL;
        $state = is_string($source['state'] ?? null) ? trim($source['state']) : '';
        $resource = is_string($source['resource'] ?? null) && '' !== trim($source['resource']) ? trim($source['resource']) : null;

        if ('code' !== $responseType) {
            return $this->json(['error' => 'unsupported_response_type', 'error_description' => 'Only response_type=code is supported.'], Status::BAD_REQUEST);
        }

        $client = $this->store->findClient($clientId);

        if (null === $client || ! in_array($redirectUri, $client['redirect_uris'], strict: true)) {
            return $this->json(['error' => 'invalid_client', 'error_description' => 'Unknown client_id or unregistered redirect_uri.'], Status::BAD_REQUEST);
        }

        if ('S256' !== $method || '' === $challenge) {
            return $this->json(['error' => 'invalid_request', 'error_description' => 'PKCE code_challenge with code_challenge_method=S256 is required.'], Status::BAD_REQUEST);
        }

        $normalizedScope = 'read-only' === $this->config->mcp ? McpOAuthStore::SCOPE_READ : McpOAuthStore::normalizeScope($scope);
        $query = [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'scope' => $normalizedScope,
        ];

        if ('' !== $state) {
            $query['state'] = $state;
        }

        if (null !== $resource) {
            $query['resource'] = $resource;
        }

        return [
            'client' => $client,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'scope' => $normalizedScope,
            'state' => $state,
            'resource' => $resource,
            'query' => $query,
        ];
    }

    /**
     * Renders the standalone OAuth 2.1 consent view for the signed-in Lapis user.
     *
     * @param array{client: array{client_id: string, client_name: string, redirect_uris: list<string>}, redirect_uri: string, code_challenge: string, scope: string, state: string, resource: ?string, query: array<string, string>} $validated
     * @param array{id: int, email: string, name: string, role: string} $user
     */
    private function consentView(array $validated, array $user): Response
    {
        $html = $this->renderer->render(new GenericView($this->paths->package('resources/views/oauth-consent.view.php'), [
            'prefix' => EditorInjector::PREFIX,
            'clientName' => $validated['client']['client_name'],
            'clientId' => $validated['client']['client_id'],
            'redirectUri' => $validated['redirect_uri'],
            'codeChallenge' => $validated['code_challenge'],
            'scope' => $validated['scope'],
            'state' => $validated['state'],
            'resource' => $validated['resource'] ?? '',
            'forceReadOnly' => 'read-only' === $this->config->mcp,
            'requireApproval' => $this->config->requireApproval,
            'user' => $user,
            'csrf' => $this->auth->token(),
        ]));

        return PassThroughExceptionRenderer::mark(
            new Ok("<!doctype html>\n{$html}")
                ->addHeader('X-Frame-Options', 'DENY')
                ->addHeader('Cache-Control', 'no-store')
                ->addHeader('X-Robots-Tag', 'noindex, nofollow'),
        );
    }

    /**
     * Appends query parameters onto an existing redirect URI safely.
     *
     * @param array<string, string> $params
     */
    private static function appendQuery(string $uri, array $params): string
    {
        $sep = str_contains($uri, '?') ? '&' : '?';

        return $uri . $sep . http_build_query($params);
    }

    /**
     * Non-cacheable JSON response for OAuth endpoints.
     *
     * @param array<string, mixed> $body
     */
    private function json(array $body, Status $status = Status::OK): Response
    {
        return PassThroughExceptionRenderer::mark(
            new Json($body, $status)
                ->addHeader('Cache-Control', 'no-store')
                ->addHeader('Pragma', 'no-cache')
                ->addHeader('X-Robots-Tag', 'noindex, nofollow'),
        );
    }
}
