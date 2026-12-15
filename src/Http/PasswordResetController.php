<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\PasswordReset;
use Lapis\Auth\PasswordResetMail;
use Lapis\Mail\MailStatus;
use Lapis\Paths;
use Lapis\View\EditorInjector;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\NotFound;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Responses\Redirect;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;
use Tempest\View\GenericView;
use Tempest\View\ViewRenderer;

use function filter_var;
use function hash_equals;
use function strlen;
use function Tempest\Intl\translate;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/**
 * "Forgot password" by e-mail. Only exists when e-mail is configured
 * (Lapis\Mail\MailStatus); otherwise every route answers 404 and the login
 * page shows no link.
 */
final readonly class PasswordResetController
{
    /** The translation key for the answer to every request for a link, whether the account exists or not. */
    private const string SENT = 'lapis.auth.if_account_exists_have_sent';

    /** Whether mail is set up, the reset links, their e-mail, and the views of the forms. */
    public function __construct(
        private MailStatus $mail,
        private PasswordReset $resets,
        private PasswordResetMail $resetMail,
        private ViewRenderer $renderer,
        private Paths $paths,
    ) {}

    /** The "forgot password" form. */
    #[Get('/_lapis/password/forgot')]
    public function form(): Response
    {
        $mailConfigured = $this->mail->configured();

        return $mailConfigured ? $this->view('password-forgot', ['email' => '', 'notice' => null]) : $this->notFound();
    }

    /** Sends the link, when the address is an account's; the answer is the same either way. */
    #[Post('/_lapis/password/forgot')]
    public function send(Request $request): Response
    {
        $mailConfigured = $this->mail->configured();

        if (! $mailConfigured) {
            return $this->notFound();
        }

        $email = trim((string) ($request->body['email'] ?? ''));

        if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->resetMail->reset($email, $request->ip?->toString() ?? 'unknown');
        }

        return $this->view('password-forgot', ['email' => '', 'notice' => translate(self::SENT)]);
    }

    /** The form for the new password, when the link's token is valid. */
    #[Get('/_lapis/password/reset')]
    public function resetForm(Request $request): Response
    {
        $mailConfigured = $this->mail->configured();

        if (! $mailConfigured) {
            return $this->notFound();
        }

        $token = (string) ($request->query['token'] ?? '');
        $valid = null !== $this->resets->find($token);

        return $valid ? $this->view('password-reset', ['token' => $token, 'error' => null]) : $this->invalid();
    }

    /** Sets the new password, then sends the user to the login page. */
    #[Post('/_lapis/password/reset')]
    public function reset(Request $request): Response
    {
        $mailConfigured = $this->mail->configured();

        if (! $mailConfigured) {
            return $this->notFound();
        }

        $token = (string) ($request->body['token'] ?? '');
        $password = (string) ($request->body['password'] ?? '');
        $confirm = (string) ($request->body['password_confirmation'] ?? '');

        $valid = null !== $this->resets->find($token);

        if (! $valid) {
            return $this->invalid();
        }

        $error = match (true) {
            strlen($password) < 8 => translate('lapis.http.password_must_at_least_8'),
            ! hash_equals($password, $confirm) => translate('lapis.http.two_passwords_not_match'),
            default => null,
        };

        if (null !== $error) {
            return PassThroughExceptionRenderer::mark($this->view('password-reset', ['token' => $token, 'error' => $error])->setStatus(Status::UNPROCESSABLE_CONTENT));
        }

        $changed = $this->resets->reset($token, $password, $request->ip?->toString());

        if (! $changed) {
            return $this->invalid();
        }

        return new Redirect(EditorInjector::PREFIX . '/login?reset=1');
    }

    /** The "link has expired" answer (410). */
    private function invalid(): Response
    {
        return PassThroughExceptionRenderer::mark($this->view('password-forgot', [
            'email' => '',
            'notice' => null,
            'error' => translate('lapis.http.link_has_expired_has_been'),
        ])->setStatus(Status::GONE));
    }

    /** The package's styled 404 page: these routes exist only when e-mail is set up. */
    private function notFound(): Response
    {
        $html = $this->renderer->render(new GenericView($this->paths->package('resources/views/404.view.php'), []));

        return PassThroughExceptionRenderer::mark(new NotFound("<!doctype html>\n{$html}"));
    }

    /**
     * One of the package's password pages, never cached and without a Referer.
     *
     * @param array<string, mixed> $data
     */
    private function view(string $name, array $data): Response
    {
        $html = $this->renderer->render(new GenericView($this->paths->package("resources/views/{$name}.view.php"), [
            'prefix' => EditorInjector::PREFIX,
            'error' => null,
            ...$data,
        ]));

        return new Ok("<!doctype html>\n{$html}")
            ->addHeader('Cache-Control', 'no-store')
            // The token must not leak to other sites through the Referer header.
            ->addHeader('Referrer-Policy', 'no-referrer');
    }
}
