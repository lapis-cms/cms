<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Mail\MailStatus;
use Lapis\Paths;
use Lapis\Plugins\PluginRegistry;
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

use function file_get_contents;
use function is_file;
use function is_string;
use function pathinfo;
use function preg_match;
use function realpath;
use function str_contains;
use function str_starts_with;
use function Tempest\Intl\translate;
use function trim;

use const PATHINFO_EXTENSION;

/**
 * Login / logout and the editor's own static files.
 */
// @mago-expect lint:cyclomatic-complexity the sign-in page and the editor's static files, one short action per route.
final readonly class EditorController
{
    /** Authentication, the site's folders, the view renderer, the plugins (their editor scripts) and the mail status (password reset links). */
    public function __construct(
        private Auth $auth,
        private Paths $paths,
        private ViewRenderer $renderer,
        private PluginRegistry $plugins,
        private MailStatus $mail,
    ) {}

    /** The sign-in page; a signed-in editor goes on to where they wanted to be. */
    #[Get('/_lapis/login')]
    public function loginForm(Request $request): Response
    {
        $signedIn = $this->auth->check();

        if ($signedIn) {
            return new Redirect(self::safeRedirect($request->get('redirect')));
        }

        $notice = match (true) {
            ($request->query['reset'] ?? null) !== null => translate('lapis.http.new_password_saved_sign_in'),
            ($request->query['expired'] ?? null) !== null => translate('lapis.http.sign_in_expired_start_again'),
            default => null,
        };

        return $this->loginView(redirect: self::safeRedirect($request->get('redirect')), notice: $notice);
    }

    /** Signs in, throttled; back to the form with an error, else on to the redirect. */
    #[Post('/_lapis/login')]
    public function login(Request $request): Response
    {
        $email = trim((string) $request->get('email', ''));
        $redirect = self::safeRedirect($request->get('redirect'));

        $ip = $request->ip?->toString();
        $scope = $this->auth->throttleScope($ip, $email);

        if (null !== $scope) {
            $this->auth->reportLockout($email, $ip, $scope);

            return PassThroughExceptionRenderer::mark(
                $this->loginView($redirect, $email, translate('lapis.http.too_many_failed_attempts_wait'))->setStatus(Status::TOO_MANY_REQUESTS),
            );
        }

        $attempted = $this->auth->attempt($email, (string) $request->get('password', ''), $ip, $request->headers->get('user-agent'), $redirect);

        if ($attempted) {
            return new Redirect($redirect);
        }

        // The password was right, and the account asks for a code too.
        $waiting = null !== $this->auth->challenge();

        if ($waiting) {
            return new Redirect(EditorInjector::PREFIX . '/login/2fa');
        }

        return PassThroughExceptionRenderer::mark(
            $this->loginView($redirect, $email, translate('lapis.http.e_mail_address_password_wrong'))->setStatus(Status::UNPROCESSABLE_CONTENT),
        );
    }

    /** Signs out. */
    #[Post('/_lapis/logout')]
    public function logout(Request $request): Response
    {
        $this->auth->logout($request->ip?->toString());

        return new Redirect(self::safeRedirect($request->get('redirect')));
    }

    /** A static asset (module, stylesheet, or font) of the editor UI. */
    #[Get('/_lapis/editor/{version}/{file:.+}')]
    public function asset(string $version, string $file): Response
    {
        $validVersion = 1 === preg_match('/^[0-9a-f]{8}$/', $version);
        $validPath = ! str_contains($file, '..') && ! str_contains($file, '\\') && ! str_contains($file, "\0") && ! str_starts_with($file, '/');
        $validName = 1 === preg_match('/^[a-z0-9_\/.-]+\.(js|css|woff2)$/', $file);

        if (! $validVersion || ! $validPath || ! $validName) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        $root = realpath($this->paths->package('resources/editor'));
        $path = realpath($this->paths->package('resources/editor', $file));
        $exists = false !== $path && is_file($path);

        if (false === $root || false === $path || ! str_starts_with($path, "{$root}/") || ! $exists) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        $ext = pathinfo($path, PATHINFO_EXTENSION);
        $type = match ($ext) {
            'js' => 'text/javascript; charset=utf-8',
            'css' => 'text/css; charset=utf-8',
            default => 'font/woff2',
        };

        return new Ok((string) file_get_contents($path))
            ->addHeader('Content-Type', $type)
            ->addHeader('Cache-Control', 'public, max-age=31536000, immutable');
    }

    /** Editor modules registered by plugins (Extend::editorScript), nothing else. */
    #[Get('/_lapis/plugins/{plugin}/{file}')]
    public function pluginScript(string $plugin, string $file): Response
    {
        $path = $this->plugins->editorScript($plugin, $file);

        if (null === $path) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        return new Ok((string) file_get_contents($path))
            ->addHeader('Content-Type', 'text/javascript; charset=utf-8')
            ->addHeader('Cache-Control', 'public, max-age=31536000, immutable');
    }

    /** A font of the editor (referenced by standalone auth views). */
    #[Get('/_lapis/fonts/{file}')]
    public function font(string $file): Response
    {
        $path = $this->paths->package('resources/editor/fonts', $file);

        $valid = 1 === preg_match('/^[a-z0-9-]+\.woff2$/', $file);
        $exists = is_file($path);
        $missing = ! $valid || ! $exists;

        if ($missing) {
            return PassThroughExceptionRenderer::mark(new NotFound('Not found'));
        }

        return new Ok((string) file_get_contents($path))
            ->addHeader('Content-Type', 'font/woff2')
            ->addHeader('Cache-Control', 'public, max-age=31536000, immutable');
    }

    /** The sign-in form. */
    private function loginView(string $redirect, string $email = '', ?string $error = null, ?string $notice = null): Response
    {
        $html = $this->renderer->render(new GenericView($this->paths->package('resources/views/login.view.php'), [
            'redirect' => $redirect,
            'email' => $email,
            'error' => $error,
            'notice' => $notice,
            'canReset' => $this->mail->configured(),
            'prefix' => EditorInjector::PREFIX,
        ]));

        return new Ok("<!doctype html>\n{$html}")
            ->addHeader('X-Frame-Options', 'DENY')
            ->addHeader('Cache-Control', 'no-store');
    }

    /** A redirect target on this site, '/' for anything else (no open redirect). */
    public static function safeRedirect(mixed $to): string
    {
        $to = is_string($to) ? $to : '/';

        // Browsers drop tabs and line breaks from URLs ("/\t/evil.com" becomes //evil.com).
        $control = 1 === preg_match('/[\x00-\x20\x7f]/', $to);

        return str_starts_with($to, '/') && ! str_starts_with($to, '//') && ! str_contains($to, '\\') && ! $control ? $to : '/';
    }
}
