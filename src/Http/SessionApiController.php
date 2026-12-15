<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\LapisConfig;
use Lapis\Settings\Settings;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function Tempest\Intl\translate;

/**
 * The editor's session: its token and editing on/off; and the global settings it saves.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
final readonly class SessionApiController
{
    /** The editor API's checks, authentication, the settings and the configuration. */
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private Settings $settings,
        private LapisConfig $config,
    ) {}

    /**
     * The current editor token. The editor calls it after the user signed in
     * again in another tab (a new login issues a new session and token).
     * Same-origin only: browsers do not let other sites read the response.
     */
    #[Get('/_lapis/api/session')]
    public function session(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        return new Json(['ok' => true, 'token' => $this->auth->token(), 'user' => $this->auth->user()]);
    }

    /** Turns edit mode on or off. */
    #[Post('/_lapis/api/mode')]
    public function mode(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $this->auth->setEditMode(EditorApi::flag($request, 'edit', default: true));

        return new Json(['ok' => true, 'editMode' => $this->auth->editMode()]);
    }

    /** Signs the user out on every other device; this browser stays signed in, with a new token. */
    #[Post('/_lapis/api/session/sign-out-everywhere')]
    public function signOutEverywhere(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        try {
            $this->auth->signOutEverywhere((int) $this->auth->id(), keepCurrent: true);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'token' => $this->auth->token()]);
    }

    /**
     * Saves settings (admins only): the saved values.
     *
     * @throws InvalidArgumentException never: locale is validated against config before saving
     */
    #[Post('/_lapis/api/settings')]
    public function saveSettings(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $rawLocale = EditorApi::string($request, 'locale');
        $locale = '' === $rawLocale ? null : $rawLocale;

        if (null !== $locale && ! $this->config->hasLocale($locale)) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $this->settings->save(EditorApi::array($request, 'values'), $locale);

        return new Json(['ok' => true, 'values' => (object) $this->settings->all($locale)]);
    }
}
