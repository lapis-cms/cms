<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Paths;
use Lapis\View\EditorInjector;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;
use Tempest\View\GenericView;
use Tempest\View\ViewRenderer;

use function Tempest\Intl\translate;

/**
 * The second step of signing in, for an account with two-factor on: the password was right (Auth::attempt()),
 * the session is not signed in until the authenticator code, or a recovery code, is too.
 */
final readonly class TwoFactorController
{
    /** Authentication, the site's folders and the view renderer. */
    public function __construct(
        private Auth $auth,
        private Paths $paths,
        private ViewRenderer $renderer,
    ) {}

    /** The code form (?recovery=1: the recovery code form); the sign-in form when no password was checked. */
    #[Get('/_lapis/login/2fa')]
    public function form(Request $request): Response
    {
        $signedIn = $this->auth->check();

        if ($signedIn) {
            return new Redirect(EditorController::safeRedirect($request->get('redirect')));
        }

        $challenge = $this->auth->challenge();

        if (null === $challenge) {
            return new Redirect(EditorInjector::PREFIX . '/login?expired=1');
        }

        return $this->view(recovery: ($request->query['recovery'] ?? null) !== null, email: $challenge['email']);
    }

    /** Checks the code, throttled like the password; on to the page the editor wanted when it is right. */
    #[Post('/_lapis/login/2fa')]
    public function verify(Request $request): Response
    {
        $challenge = $this->auth->challenge();

        if (null === $challenge) {
            return new Redirect(EditorInjector::PREFIX . '/login?expired=1');
        }

        $recovery = '' !== (string) $request->get('recovery', '');
        $ip = $request->ip?->toString();

        $throttled = $this->auth->twoFactorThrottled($ip, $challenge['email']);

        if ($throttled) {
            return PassThroughExceptionRenderer::mark(
                $this->view($recovery, $challenge['email'], translate('lapis.http.too_many_failed_attempts_wait'))->setStatus(Status::TOO_MANY_REQUESTS),
            );
        }

        $right = $this->auth->completeChallenge((string) $request->get('code', ''), $recovery, $ip, $request->headers->get('user-agent'));

        if ($right) {
            return new Redirect(EditorController::safeRedirect($challenge['redirect']));
        }

        $message = $recovery ? translate('lapis.http.recovery_code_wrong') : translate('lapis.http.two_factor_code_wrong');

        return PassThroughExceptionRenderer::mark($this->view($recovery, $challenge['email'], $message)->setStatus(Status::UNPROCESSABLE_CONTENT));
    }

    /** The package's code page, never cached. */
    private function view(bool $recovery, string $email, ?string $error = null): Response
    {
        $html = $this->renderer->render(new GenericView($this->paths->package('resources/views/two-factor.view.php'), [
            'prefix' => EditorInjector::PREFIX,
            'recovery' => $recovery,
            'email' => $email,
            'error' => $error,
        ]));

        return new Ok("<!doctype html>\n{$html}")
            ->addHeader('X-Frame-Options', 'DENY')
            ->addHeader('Cache-Control', 'no-store');
    }
}
