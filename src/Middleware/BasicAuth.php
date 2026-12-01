<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Auth\Auth;
use Lapis\Http\PageCacheRules;
use Lapis\Http\PassThroughExceptionRenderer;
use Lapis\Http\SecurityHeaders;
use Override;
use SensitiveParameter;
use Tempest\Cryptography\Password\PasswordHasher;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function addcslashes;
use function base64_decode;
use function explode;
use function hash_equals;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function Tempest\Container\get;
use function Tempest\Intl\translate;

/**
 * HTTP Basic auth, e.g. for a staging site or a client area.
 * The password may be plain or a password_hash() hash. Signed-in editors
 * are let through.
 *
 *   return [new BasicAuth('client', env('CLIENT_PASSWORD'))];
 */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class BasicAuth implements HttpMiddleware
{
    /** The user name, the password (or its hash), the realm the browser shows, and whether signed-in editors pass. */
    public function __construct(
        private string $user,
        #[SensitiveParameter]
        private string $password,
        private string $realm = 'Protected page',
        private bool $allowEditors = true,
    ) {}

    /** Lets the right user name and password through (and editors, if allowed); asks the browser for them otherwise. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $editor = $this->allowEditors && get(Auth::class)->check();
        [$user, $password] = self::credentials($request);
        $known = $editor || null !== $user && hash_equals($this->user, $user) && $this->passwordMatches((string) $password);

        if ($known) {
            // Never cache a password-protected page in PageCache or shared proxies.
            get(PageCacheRules::class)->enabled = false;

            return SecurityHeaders::replace($next($request), 'Cache-Control', 'private, no-store');
        }

        return PassThroughExceptionRenderer::mark(new GenericResponse(
            status: Status::UNAUTHORIZED,
            body: translate('lapis.middleware.page_needs_password'),
            headers: [
                'WWW-Authenticate' => 'Basic realm="' . addcslashes($this->realm, characters: '"\\') . '", charset="UTF-8"',
                'Content-Type' => 'text/plain; charset=utf-8',
                'Cache-Control' => 'no-store',
            ],
        ));
    }

    /** Whether the given password is the right one. */
    private function passwordMatches(string $given): bool
    {
        // A hash (Tempest's PasswordHasher or PHP's password_hash()), or the password itself.
        return str_starts_with($this->password, '$')
            ? get(PasswordHasher::class)->verify($given, $this->password)
            : hash_equals($this->password, $given);
    }

    /**
     * The user name and password of the Authorization header (null without them).
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function credentials(Request $request): array
    {
        $header = (string) $request->headers->get('authorization');
        $m = [];
        $matched = 1 === preg_match('/^Basic\s+(\S+)$/i', $header, $m);

        if (! $matched) {
            return [null, null];
        }

        $decoded = base64_decode($m[1] ?? '', strict: true);

        if (false === $decoded || ! str_contains($decoded, ':')) {
            return [null, null];
        }

        [$user, $password] = explode(':', $decoded, limit: 2) + [1 => ''];

        return [$user, $password];
    }
}
