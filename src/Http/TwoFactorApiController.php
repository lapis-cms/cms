<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Auth\TwoFactor;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function Tempest\Intl\translate;

/**
 * Editor API of the account's two-factor sign-in (the "Account" panel): any signed-in user, for their own account.
 * Turning it off or making new recovery codes needs the password or a current authenticator code.
 */
// @mago-expect lint:cyclomatic-complexity the account's two-factor endpoints with their guards, one short action per route.
final readonly class TwoFactorApiController
{
    /** The editor API's checks, authentication and the two-factor service. */
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private TwoFactor $twoFactor,
    ) {}

    /** Whether it is on, and how many recovery codes are left. */
    #[Get('/_lapis/api/2fa')]
    public function status(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $id = (int) $this->auth->id();
        $enabled = $this->twoFactor->enabled($id);

        return new Json(['ok' => true, 'enabled' => $enabled, 'recovery_remaining' => $enabled ? $this->twoFactor->remainingRecoveryCodes($id) : 0]);
    }

    /** Step 1: a new secret and its QR code (an SVG made here), not asking for codes yet. */
    #[Post('/_lapis/api/2fa/setup')]
    public function setup(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        try {
            $setup = $this->twoFactor->setup((int) $this->auth->id());
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, ...$setup, 'issuer' => $this->twoFactor->issuer()]);
    }

    /** Step 2: the code from the app turns it on; the answer holds the recovery codes, shown once (step 3). */
    #[Post('/_lapis/api/2fa/confirm')]
    public function confirm(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $id = (int) $this->auth->id();
        $ip = $request->ip?->toString();

        $throttled = $this->auth->twoFactorThrottled($ip, $this->auth->user()['email'] ?? '');

        if ($throttled) {
            return EditorApi::error(translate('lapis.http.too_many_failed_attempts_wait'), Status::TOO_MANY_REQUESTS);
        }

        $codes = $this->twoFactor->confirm($id, EditorApi::string($request, 'code'));

        if (null === $codes) {
            $this->auth->recordTwoFactorFailure($ip);

            return EditorApi::error(translate('lapis.http.two_factor_code_wrong'));
        }

        return new Json(['ok' => true, 'recovery_codes' => $codes]);
    }

    /** New recovery codes (the old ones stop working): password or code needed. */
    #[Post('/_lapis/api/2fa/recovery')]
    public function recovery(Request $request): Response
    {
        $refused = $this->refuse($request);

        if (null !== $refused) {
            return $refused;
        }

        try {
            $codes = $this->twoFactor->regenerateRecoveryCodes((int) $this->auth->id());
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'recovery_codes' => $codes]);
    }

    /** Turns two-factor off: password or code needed. */
    #[Post('/_lapis/api/2fa/disable')]
    public function disable(Request $request): Response
    {
        $refused = $this->refuse($request);

        if (null !== $refused) {
            return $refused;
        }

        $this->twoFactor->disable((int) $this->auth->id());

        return new Json(['ok' => true, 'enabled' => false]);
    }

    /** Null when the request may go on: signed in, with the token, and the right password (or a current code). */
    private function refuse(Request $request): ?Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $password = EditorApi::string($request, 'password');
        $code = EditorApi::string($request, 'code');
        $ip = $request->ip?->toString();

        if ('' === $password && '' === $code) {
            return EditorApi::error(translate('lapis.http.confirm_with_password_or_code'));
        }

        $throttled = $this->auth->identityThrottled($password, $ip);

        if ($throttled) {
            return EditorApi::error(translate('lapis.http.too_many_failed_attempts_wait'), Status::TOO_MANY_REQUESTS);
        }

        $confirmed = $this->auth->confirmIdentity($password, $code, $ip);

        return $confirmed ? null : EditorApi::error(translate('lapis.http.password_or_code_wrong'));
    }
}
