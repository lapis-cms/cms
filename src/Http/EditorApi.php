<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Validation\ValueType;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;

use function is_array;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function Tempest\Intl\translate;

/**
 * @internal What every editor API endpoint shares: the checks it starts with
 * (deny()), its JSON errors (error()) and how it reads the request (input()).
 *
 *   if ($denied = $this->api->deny($request, write: true, ability: 'settings')) {
 *       return $denied;
 *   }
 */
// @mago-expect lint:cyclomatic-complexity small input coercion helpers alongside auth checks.
final readonly class EditorApi
{
    /** Who is signed in. */
    public function __construct(
        private Auth $auth,
    ) {}

    /**
     * Null when the request may go on; else the response refusing it: signed in
     * (401), the X-Lapis-Token header for writes (403), the role's ability when
     * one is named (403).
     */
    public function deny(Request $request, bool $write = false, ?string $ability = null): ?Response
    {
        $signedIn = $this->auth->check();

        if (! $signedIn) {
            return self::error(translate('lapis.http.please_sign_in'), Status::UNAUTHORIZED);
        }

        // The token is checked for writing requests only.
        $tokenValid = ! $write || $this->auth->verifyToken($request->headers->get('x-lapis-token'));

        if (! $tokenValid) {
            return self::error(translate('lapis.http.invalid_token_please_reload_page'), Status::FORBIDDEN);
        }

        $allowed = null === $ability || $this->auth->can($ability);

        return $allowed ? null : self::error(translate('lapis.common.only_admins_can'), Status::FORBIDDEN);
    }

    /**
     * {"ok": false, "error": …}, passed through Tempest's error pages.
     *
     * @param array<string, mixed> $extra
     */
    public static function error(string $message, Status $status = Status::UNPROCESSABLE_CONTENT, array $extra = []): Response
    {
        return PassThroughExceptionRenderer::mark(new Json(['ok' => false, 'error' => $message, ...$extra], $status));
    }

    /**
     * Raw request input: Tempest's Request::get() wraps arrays in ImmutableArray.
     *
     * @pure
     */
    public static function input(Request $request, string $key, mixed $default = null): mixed
    {
        return $request->body[$key] ?? $request->query[$key] ?? $default;
    }

    /** A yes/no input (ValueType::yes()), or $default when it is not given. */
    public static function flag(Request $request, string $key, bool $default = false): bool
    {
        /** @var mixed $value */
        $value = self::input($request, $key);

        return null === $value ? $default : ValueType::yes($value);
    }

    /** A scalar string input; non-scalars (arrays/objects/null) return $default without warning. */
    public static function string(Request $request, string $key, string $default = ''): string
    {
        /** @var mixed $value */
        $value = self::input($request, $key);

        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : $default;
    }

    /** An integer input; non-numeric inputs return $default without warning. */
    public static function int(Request $request, string $key, int $default = 0): int
    {
        /** @var mixed $value */
        $value = self::input($request, $key);

        return is_int($value) || is_float($value) || is_string($value) && is_numeric($value) ? (int) $value : $default;
    }

    /**
     * An array input (a JSON object or list); anything else is [].
     *
     * @return array<array-key, mixed>
     */
    public static function array(Request $request, string $key): array
    {
        /** @var mixed $value */
        $value = self::input($request, $key);

        return is_array($value) ? $value : [];
    }
}
