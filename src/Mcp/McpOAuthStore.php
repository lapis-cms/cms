<?php

declare(strict_types=1);

namespace Lapis\Mcp;

use InvalidArgumentException;
use Lapis\Auth\User;
use Lapis\Database\Db;
use SensitiveParameter;
use Tempest\Container\Singleton;

use function array_filter;
use function array_values;
use function base64_encode;
use function bin2hex;
use function hash;
use function hash_equals;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_substr;
use function parse_url;
use function preg_match;
use function random_bytes;
use function rtrim;
use function str_contains;
use function strlen;
use function strtolower;
use function strtotime;
use function strtr;
use function Tempest\Clock\now;
use function trim;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_URL_FRAGMENT;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Storage and cryptographic verification for OAuth 2.1 MCP clients, PKCE S256
 * authorization codes, rotating OAuth tokens, and personal connection keys.
 *
 * Raw tokens and authorization codes are NEVER stored: only SHA-256 hex hashes
 * live in the database. Every token check loads the user fresh from `users` so
 * disabled accounts and password changes / "sign out everywhere" revoke MCP
 * access immediately.
 *
 * @internal
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods OAuth 2.1 dynamic client, PKCE code exchange, refresh rotation, and token lifecycle store.
#[Singleton]
final readonly class McpOAuthStore
{
    /** Scope allowing draft-first authoring and role-permitted MCP tools. */
    public const string SCOPE_FULL = 'mcp:full';

    /** Scope restricting the caller strictly to read-only MCP tools & resources. */
    public const string SCOPE_READ = 'mcp:read';

    /** Authorization code lifetime in seconds (5 minutes). */
    public const int CODE_TTL = 300;

    /** OAuth access token lifetime in seconds (1 hour). */
    public const int ACCESS_TTL = 3600;

    /** OAuth refresh token lifetime in seconds (30 days). */
    public const int REFRESH_TTL = 2_592_000;

    /** Autowired database connection. */
    public function __construct(
        private Db $db,
    ) {}

    /**
     * Registers a dynamic OAuth 2.1 public client (RFC 7591).
     *
     * @param list<mixed> $redirectUris
     * @return array{client_id: string, client_name: string, redirect_uris: list<string>, token_endpoint_auth_method: string}
     * @throws InvalidArgumentException when redirect_uris are missing or unsafe
     */
    public function registerClient(string $clientName, array $redirectUris): array
    {
        $cleanName = trim($clientName);
        $cleanName = '' === $cleanName ? 'AI Assistant' : mb_substr($cleanName, start: 0, length: 120);
        $cleanUris = [];

        /** @var mixed $uri */
        foreach ($redirectUris as $uri) {
            $valid = is_string($uri) && self::validRedirectUri($uri);

            if (! $valid) {
                throw new InvalidArgumentException('Every redirect_uri must be a valid https:// or loopback http://localhost URL without fragments.');
            }

            $cleanUris[] = trim($uri);
        }

        if ([] === $cleanUris) {
            throw new InvalidArgumentException('At least one valid redirect_uri is required.');
        }

        $clientId = 'lapis_cli_' . bin2hex(random_bytes(16));
        $this->db->insert('mcp_clients', [
            'client_id' => $clientId,
            'client_name' => $cleanName,
            'redirect_uris' => (string) json_encode($cleanUris, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => Db::now(),
        ]);

        return [
            'client_id' => $clientId,
            'client_name' => $cleanName,
            'redirect_uris' => $cleanUris,
            'token_endpoint_auth_method' => 'none',
        ];
    }

    /**
     * Looks up a registered OAuth client by `client_id`.
     *
     * @return array{client_id: string, client_name: string, redirect_uris: list<string>}|null
     */
    public function findClient(string $clientId): ?array
    {
        /** @var array{client_id: string, client_name: string, redirect_uris: string}|null $row */
        $row = $this->db->first('SELECT client_id, client_name, redirect_uris FROM mcp_clients WHERE client_id = ?', [trim($clientId)]);

        if (null === $row) {
            return null;
        }

        /** @var mixed $decoded */
        $decoded = json_decode($row['redirect_uris'], associative: true);
        $uris = is_array($decoded) ? array_values(array_filter($decoded, is_string(...))) : [];

        return [
            'client_id' => $row['client_id'],
            'client_name' => $row['client_name'],
            'redirect_uris' => $uris,
        ];
    }

    /**
     * Issues a single-use, 5-minute PKCE S256 authorization code.
     *
     * @throws InvalidArgumentException when the code challenge or scope is invalid
     */
    // @mago-expect lint:excessive-parameter-list OAuth 2.1 authorization code parameters (RFC 6749 + PKCE + RFC 8707 resource).
    public function issueAuthCode(string $clientId, int $userId, string $redirectUri, string $codeChallenge, string $scope, ?string $resource = null): string
    {
        $validChallenge = 1 === preg_match('/^[A-Za-z0-9\-_]{43,128}$/', $codeChallenge);

        if (! $validChallenge) {
            throw new InvalidArgumentException('Invalid PKCE S256 code_challenge.');
        }

        $now = now()->getTimestamp()->getSeconds();
        $this->db->run('DELETE FROM mcp_auth_codes WHERE expires_at < ?', [$now]);

        $rawCode = 'lapis_code_' . bin2hex(random_bytes(24));
        $this->db->insert('mcp_auth_codes', [
            'code_hash' => hash('sha256', $rawCode),
            'client_id' => $clientId,
            'user_id' => $userId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $codeChallenge,
            'scope' => self::normalizeScope($scope),
            'resource' => null === $resource || '' === trim($resource) ? null : mb_substr(trim($resource), start: 0, length: 255),
            'expires_at' => $now + self::CODE_TTL,
            'created_at' => Db::now(),
        ]);

        return $rawCode;
    }

    /**
     * Atomically consumes an authorization code, verifies PKCE S256, and issues access + refresh tokens.
     *
     * @return array{access_token: string, token_type: 'Bearer', expires_in: int, refresh_token: string, scope: string, user_id: int, client_name: string}
     * @throws InvalidArgumentException when the code, client, redirect URI, or PKCE verifier is invalid
     */
    public function exchangeCode(#[SensitiveParameter] string $code, string $clientId, string $redirectUri, #[SensitiveParameter] string $codeVerifier): array
    {
        $codeHash = hash('sha256', trim($code));
        /** @var array{id: int|string, client_id: string, user_id: int|string, redirect_uri: string, code_challenge: string, scope: string, expires_at: int|string}|null $row */
        $row = $this->db->first(
            'SELECT id, client_id, user_id, redirect_uri, code_challenge, scope, expires_at FROM mcp_auth_codes WHERE code_hash = ?',
            [$codeHash],
        );

        if (null === $row) {
            throw new InvalidArgumentException('Invalid or already used authorization code.');
        }

        // Always consume single-use code immediately (even on verification mismatch).
        $this->db->run('DELETE FROM mcp_auth_codes WHERE id = ?', [(int) $row['id']]);

        $now = now()->getTimestamp()->getSeconds();

        if ((int) $row['expires_at'] < $now) {
            throw new InvalidArgumentException('Authorization code has expired.');
        }

        if ($row['client_id'] !== $clientId || $row['redirect_uri'] !== $redirectUri) {
            throw new InvalidArgumentException('Client or redirect_uri mismatch.');
        }

        $pkceOk = self::verifyPkce($codeVerifier, $row['code_challenge']);

        if (! $pkceOk) {
            throw new InvalidArgumentException('PKCE code_verifier verification failed.');
        }

        $client = $this->findClient($clientId);
        $clientName = $client['client_name'] ?? 'AI Assistant';
        $userId = (int) $row['user_id'];
        $user = $this->activeUser($userId);

        if (null === $user) {
            throw new InvalidArgumentException('User account is no longer active.');
        }

        $issued = $this->issueOAuthTokens($userId, $clientId, $clientName, $row['scope']);

        return [...$issued, 'user_id' => $userId, 'client_name' => $clientName];
    }

    /**
     * Rotates an OAuth refresh token for a fresh access + refresh token pair.
     *
     * @return array{access_token: string, token_type: 'Bearer', expires_in: int, refresh_token: string, scope: string}
     * @throws InvalidArgumentException when the refresh token is invalid, expired, or revoked
     */
    public function refresh(#[SensitiveParameter] string $refreshToken, string $clientId): array
    {
        $refreshHash = hash('sha256', trim($refreshToken));
        /** @var array{id: int|string, user_id: int|string, client_id: ?string, client_name: string, scope: string, refresh_expires_at: int|string|null, revoked_at: ?string, created_at: string}|null $row */
        $row = $this->db->first(
            'SELECT id, user_id, client_id, client_name, scope, refresh_expires_at, revoked_at, created_at FROM mcp_tokens WHERE refresh_hash = ?',
            [$refreshHash],
        );

        if (null === $row || null !== $row['revoked_at']) {
            throw new InvalidArgumentException('Invalid or revoked refresh token.');
        }

        $now = now()->getTimestamp()->getSeconds();
        $refreshExp = null === $row['refresh_expires_at'] ? 0 : (int) $row['refresh_expires_at'];

        if ($refreshExp < $now || $row['client_id'] !== $clientId) {
            throw new InvalidArgumentException('Refresh token expired or client mismatch.');
        }

        $userId = (int) $row['user_id'];
        $user = $this->activeUser($userId, $row['created_at']);

        if (null === $user) {
            $this->db->update('mcp_tokens', ['revoked_at' => Db::now()], 'id = ?', [(int) $row['id']]);

            throw new InvalidArgumentException('User account is disabled or password changed.');
        }

        // Rotate: revoke old row and issue a fresh token pair.
        $this->db->update('mcp_tokens', ['revoked_at' => Db::now()], 'id = ?', [(int) $row['id']]);

        return $this->issueOAuthTokens($userId, $clientId, $row['client_name'], $row['scope']);
    }

    /**
     * Creates a named personal Bearer token for a Lapis user (shown once in Account panel).
     *
     * @return array{id: int, token: string, client_name: string, scope: string, created_at: string}
     */
    public function createPersonalToken(int $userId, string $name, string $scope = self::SCOPE_FULL): array
    {
        $cleanName = trim($name);
        $cleanName = '' === $cleanName ? 'Personal key' : mb_substr($cleanName, start: 0, length: 120);
        $cleanScope = self::normalizeScope($scope);
        $raw = 'lapis_pat_' . bin2hex(random_bytes(24));
        $createdAt = Db::now();

        $id = $this->db->insert('mcp_tokens', [
            'user_id' => $userId,
            'client_id' => null,
            'client_name' => $cleanName,
            'access_hash' => hash('sha256', $raw),
            'refresh_hash' => null,
            'scope' => $cleanScope,
            'expires_at' => null,
            'refresh_expires_at' => null,
            'last_used_at' => null,
            'revoked_at' => null,
            'created_at' => $createdAt,
        ]);

        return [
            'id' => $id,
            'token' => $raw,
            'client_name' => $cleanName,
            'scope' => $cleanScope,
            'created_at' => $createdAt,
        ];
    }

    /**
     * Authenticates a Bearer access or personal token against `mcp_tokens` and fresh `users`.
     *
     * @return array{token_id: int, user_id: int, user_name: string, user_email: string, role: string, scope: string, client_name: string}|null
     */
    public function authenticateToken(#[SensitiveParameter] string $token): ?array
    {
        $trimmed = trim($token);

        if (strlen($trimmed) < 16) {
            return null;
        }

        /** @var array{id: int|string, user_id: int|string, client_name: string, scope: string, expires_at: int|string|null, last_used_at: ?string, revoked_at: ?string, created_at: string}|null $row */
        $row = $this->db->first(
            'SELECT id, user_id, client_name, scope, expires_at, last_used_at, revoked_at, created_at FROM mcp_tokens WHERE access_hash = ?',
            [hash('sha256', $trimmed)],
        );

        if (null === $row || null !== $row['revoked_at']) {
            return null;
        }

        $now = now()->getTimestamp()->getSeconds();

        if (null !== $row['expires_at'] && (int) $row['expires_at'] < $now) {
            return null;
        }

        $userId = (int) $row['user_id'];
        $user = $this->activeUser($userId, $row['created_at']);

        if (null === $user) {
            return null;
        }

        $tokenId = (int) $row['id'];
        $this->touchLastUsed($tokenId, $row['last_used_at'], $now);

        return [
            'token_id' => $tokenId,
            'user_id' => $userId,
            'user_name' => $user->displayName(),
            'user_email' => $user->email,
            'role' => $user->role()->value,
            'scope' => $row['scope'],
            'client_name' => $row['client_name'],
        ];
    }

    /**
     * Lists active (unrevoked) connected AI assistants and personal keys for a user.
     *
     * @return list<array{id: int, client_name: string, kind: 'oauth'|'personal', scope: string, last_used_at: ?string, created_at: string}>
     */
    public function listForUser(int $userId): array
    {
        /** @var list<array{id: int|string, client_id: ?string, client_name: string, scope: string, last_used_at: ?string, created_at: string}> $rows */
        $rows = $this->db->all(
            'SELECT id, client_id, client_name, scope, last_used_at, created_at FROM mcp_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY id DESC',
            [$userId],
        );

        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row['id'],
                'client_name' => $row['client_name'],
                'kind' => null === $row['client_id'] ? 'personal' : 'oauth',
                'scope' => $row['scope'],
                'last_used_at' => $row['last_used_at'],
                'created_at' => $row['created_at'],
            ];
        }

        return $items;
    }

    /** Revokes a single token owned by $userId. */
    public function revoke(int $tokenId, int $userId): bool
    {
        $row = $this->db->first('SELECT id FROM mcp_tokens WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [$tokenId, $userId]);

        if (null === $row) {
            return false;
        }

        $this->db->update('mcp_tokens', ['revoked_at' => Db::now()], 'id = ?', [$tokenId]);

        return true;
    }

    /** Revokes every active MCP token for $userId. */
    public function revokeAllForUser(int $userId): int
    {
        $count = (int) $this->db->value('SELECT COUNT(*) FROM mcp_tokens WHERE user_id = ? AND revoked_at IS NULL', [$userId]);

        if ($count > 0) {
            $this->db->update('mcp_tokens', ['revoked_at' => Db::now()], 'user_id = ? AND revoked_at IS NULL', [$userId]);
        }

        return $count;
    }

    /** Normalizes any requested OAuth scope string to `mcp:read` or `mcp:full`. */
    public static function normalizeScope(string $scope): string
    {
        $clean = strtolower(trim($scope));

        return self::SCOPE_READ === $clean || 'read' === $clean || 'read-only' === $clean
            ? self::SCOPE_READ
            : self::SCOPE_FULL;
    }

    /** Validates an OAuth 2.1 redirect URI (https:// or loopback http://, no fragments). */
    public static function validRedirectUri(string $uri): bool
    {
        $trimmed = trim($uri);
        $hasControl = 1 === preg_match('/[\x00-\x20\x7f]/', $trimmed);

        if ('' === $trimmed || str_contains($trimmed, '#') || $hasControl) {
            return false;
        }

        $fragment = parse_url($trimmed, PHP_URL_FRAGMENT);

        if (is_string($fragment) && '' !== $fragment) {
            return false;
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($trimmed, PHP_URL_HOST));

        if ('' === $host) {
            return false;
        }

        if ('https' === $scheme) {
            return true;
        }

        return 'http' === $scheme && in_array($host, ['localhost', '127.0.0.1', '[::1]', '::1'], strict: true);
    }

    /** Verifies a PKCE S256 code_verifier against its stored code_challenge. */
    public static function verifyPkce(#[SensitiveParameter] string $verifier, string $challenge): bool
    {
        $validLen = strlen($verifier) >= 43 && strlen($verifier) <= 128;

        if (! $validLen) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, binary: true)), from: '+/', to: '-_'), characters: '=');

        return hash_equals($challenge, $computed);
    }

    /**
     * Inserts a new OAuth access + refresh token row and returns the plaintext pair once.
     *
     * @return array{access_token: string, token_type: 'Bearer', expires_in: int, refresh_token: string, scope: string}
     */
    private function issueOAuthTokens(int $userId, string $clientId, string $clientName, string $scope): array
    {
        $now = now()->getTimestamp()->getSeconds();
        $access = 'lapis_at_' . bin2hex(random_bytes(24));
        $refresh = 'lapis_rt_' . bin2hex(random_bytes(24));
        $cleanScope = self::normalizeScope($scope);

        $this->db->insert('mcp_tokens', [
            'user_id' => $userId,
            'client_id' => $clientId,
            'client_name' => $clientName,
            'access_hash' => hash('sha256', $access),
            'refresh_hash' => hash('sha256', $refresh),
            'scope' => $cleanScope,
            'expires_at' => $now + self::ACCESS_TTL,
            'refresh_expires_at' => $now + self::REFRESH_TTL,
            'last_used_at' => null,
            'revoked_at' => null,
            'created_at' => Db::now(),
        ]);

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => $cleanScope,
        ];
    }

    /** Returns the active User when not disabled and not invalidated by a password change / sign-out-everywhere. */
    private function activeUser(int $userId, ?string $tokenCreatedAt = null): ?User
    {
        $user = User::findById($userId);

        if (! $user instanceof User || null !== $user->disabled_at) {
            return null;
        }

        if (null !== $tokenCreatedAt && null !== $user->password_changed_at) {
            $issuedTs = strtotime($tokenCreatedAt);

            if (false !== $issuedTs && $issuedTs < $user->password_changed_at) {
                return null;
            }
        }

        return $user;
    }

    /** Updates `last_used_at` at most once per 60 seconds to keep writes light. */
    private function touchLastUsed(int $tokenId, ?string $lastUsedAt, int $now): void
    {
        $lastTs = null === $lastUsedAt ? 0 : (int) strtotime($lastUsedAt);

        if (($now - $lastTs) < 60) {
            return;
        }

        $this->db->update('mcp_tokens', ['last_used_at' => Db::now()], 'id = ?', [$tokenId]);
    }
}
