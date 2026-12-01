<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Settings\Settings;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Router\Get;
use Tempest\Router\Post;

/**
 * The editor's session: its token and editing on/off; and the global settings it saves.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
final readonly class SessionApiController
{
    /** The editor API's checks, authentication and the settings. */
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private Settings $settings,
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

    /** Saves settings (admins only): the saved values. */
    #[Post('/_lapis/api/settings')]
    public function saveSettings(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'settings');

        if (null !== $denied) {
            return $denied;
        }

        $this->settings->save(EditorApi::array($request, 'values'));

        return new Json(['ok' => true, 'values' => (object) $this->settings->all()]);
    }
}
