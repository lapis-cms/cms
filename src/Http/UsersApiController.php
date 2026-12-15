<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Audit\AuditLog;
use Lapis\Auth\Auth;
use Lapis\Auth\PasswordResetMail;
use Lapis\Auth\Role;
use Lapis\Auth\TwoFactor;
use Lapis\Mail\MailStatus;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_column;
use function array_combine;
use function array_map;
use function base64_encode;
use function filter_var;
use function gmdate;
use function in_array;
use function is_scalar;
use function is_string;
use function mb_strtolower;
use function mb_substr;
use function random_bytes;
use function rtrim;
use function strtr;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;

use const FILTER_VALIDATE_EMAIL;

/** Editor API of the "Users" and "Log" panels (admins only). */
// @mago-expect lint:cyclomatic-complexity,excessive-parameter-list the editor's user endpoints with their guards (never the last admin, never oneself).
final readonly class UsersApiController
{
    /** The editor API's checks, authentication, the audit log, the mail status, invitation mail and two-factor. */
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private AuditLog $log,
        private MailStatus $mail,
        private PasswordResetMail $resetMail,
        private TwoFactor $twoFactor,
    ) {}

    /** The users, and who is asking. */
    #[Get('/_lapis/api/users')]
    public function list(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        return new Json([
            'items' => $this->auth->users(),
            'me' => $this->auth->id(),
            'roles' => array_combine(array_column(Role::cases(), 'value'), array_map(static fn (Role $r): string => $r->label(), Role::cases())),
            'mail' => $this->mail->configured(),
        ]);
    }

    /**
     * A new user. Without e-mail the answer carries a generated password, shown
     * once to the admin; with e-mail the user also gets a link to set their own.
     */
    #[Post('/_lapis/api/users')]
    public function create(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        $body = $request->body;
        $email = mb_strtolower(trim((string) ($body['email'] ?? '')));
        $role = Role::tryFrom((string) ($body['role'] ?? 'editor'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->invalid(['email' => translate('lapis.common.enter_valid_e_mail_address')]);
        }

        if (null === $role) {
            return $this->invalid(['role' => translate('lapis.common.choose_one_options')]);
        }

        $exists = in_array($email, array_column($this->auth->users(), 'email'), strict: true);

        if ($exists) {
            return $this->invalid(['email' => translate('lapis.http.user_already_exists')]);
        }

        $password = rtrim(strtr(base64_encode(random_bytes(12)), from: '+/', to: '-_'), characters: '=');
        $id = $this->auth->createUser($email, $password, mb_substr(trim((string) ($body['name'] ?? '')), start: 0, length: 80), $role);
        $invited = false;

        $mailConfigured = $this->mail->configured();

        if ($mailConfigured) {
            $invited = $this->resetMail->invite($email, $request->ip?->toString() ?? 'unknown');
        }

        return new Json(['ok' => true, 'id' => $id, 'password' => $password, 'invited' => $invited]);
    }

    /** Changes a user's name, role or disabled state; never the last admin away. */
    #[Post('/_lapis/api/users/update')]
    public function update(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');
        /** @var mixed $givenRole */
        $givenRole = $request->body['role'] ?? null;
        $role = null === $givenRole ? null : Role::tryFrom(is_string($givenRole) ? $givenRole : '');

        if (null !== $givenRole && null === $role) {
            return $this->invalid(['role' => translate('lapis.common.choose_one_options')]);
        }

        $disabled = null === ($request->body['disabled'] ?? null) ? null : EditorApi::flag($request, 'disabled');
        /** @var mixed $name */
        $name = $request->body['name'] ?? null;

        // Your own account: no locking yourself out by accident.
        $lockout = $id === $this->auth->id() && (null !== $role && Role::Admin !== $role || true === $disabled);

        if ($lockout) {
            return EditorApi::error(translate('lapis.http.cannot_take_away_own_admin'));
        }

        try {
            $this->auth->updateUser($id, $role, $disabled, is_scalar($name) ? mb_substr(trim((string) $name), start: 0, length: 80) : null);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'items' => $this->auth->users()]);
    }

    /** Turns another user's two-factor off (a lost phone and recovery codes); your own is turned off in your account, with your password. */
    #[Post('/_lapis/api/users/two-factor-reset')]
    public function resetTwoFactor(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');

        $own = $id === $this->auth->id();

        if ($own) {
            return EditorApi::error(translate('lapis.http.cannot_reset_own_two_factor'));
        }

        $known = in_array($id, array_column($this->auth->users(), 'id'), strict: true);

        if (! $known) {
            return EditorApi::error(translate('lapis.auth.no_such_user'));
        }

        $this->twoFactor->disable($id, 'two_factor_reset');

        return new Json(['ok' => true, 'items' => $this->auth->users()]);
    }

    /** Signs a user out on every device (the panel offers it for other accounts). */
    #[Post('/_lapis/api/users/sign-out')]
    public function signOut(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');

        try {
            $this->auth->signOutEverywhere($id);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'items' => $this->auth->users()]);
    }

    /** Deletes a user; never oneself or the last admin. */
    #[Post('/_lapis/api/users/delete')]
    public function delete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'users');

        if (null !== $denied) {
            return $denied;
        }

        $id = (int) ($request->body['id'] ?? 0);

        $own = $id === $this->auth->id();

        if ($own) {
            return EditorApi::error(translate('lapis.http.cannot_delete_own_account'));
        }

        try {
            $this->auth->deleteUser($id);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'items' => $this->auth->users()]);
    }

    /** The audit log: ?user=3&action=page&offset=50 */
    #[Get('/_lapis/api/log')]
    public function log(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'log');

        if (null !== $denied) {
            return $denied;
        }

        $user = EditorApi::string($request, 'user');

        return new Json($this->log->list(
            userId: '' === $user ? null : (int) $user,
            action: (string) ($request->query['action'] ?? ''),
            limit: 50,
            offset: (int) ($request->query['offset'] ?? 0),
        ));
    }

    /** Exports the audit log as CSV or JSON: ?format=csv|json&user=3&action=page&from=2026-01-01&to=2026-12-31 */
    #[Get('/_lapis/api/log/export')]
    public function exportLog(Request $request): Response
    {
        $denied = $this->api->deny($request, ability: 'log');

        if (null !== $denied) {
            return $denied;
        }

        $format = mb_strtolower(trim((string) ($request->query['format'] ?? 'csv')));

        if (! in_array($format, ['csv', 'json'], strict: true)) {
            return EditorApi::error(translate('lapis.common.choose_one_options'), Status::UNPROCESSABLE_CONTENT);
        }

        $user = EditorApi::string($request, 'user');
        $userId = '' === $user ? null : (int) $user;
        $action = (string) ($request->query['action'] ?? '');
        $from = trim((string) ($request->query['from'] ?? ''));
        $to = trim((string) ($request->query['to'] ?? ''));
        $date = gmdate('Y-m-d', now()->getTimestamp()->getSeconds());

        if ('json' === $format) {
            return new Ok($this->log->json($userId, $action, '' === $from ? null : $from, '' === $to ? null : $to))
                ->addHeader('Content-Type', 'application/json')
                ->addHeader('Content-Disposition', "attachment; filename=\"audit-log-{$date}.json\"")
                ->addHeader('Cache-Control', 'private, no-store');
        }

        return new Ok($this->log->csv($userId, $action, '' === $from ? null : $from, '' === $to ? null : $to))
            ->addHeader('Content-Type', 'text/csv; charset=utf-8')
            ->addHeader('Content-Disposition', "attachment; filename=\"audit-log-{$date}.csv\"")
            ->addHeader('Cache-Control', 'private, no-store');
    }

    /** @param array<string, string> $errors */
    private function invalid(array $errors): Response
    {
        return EditorApi::error(translate('lapis.common.please_check_fields_marked_in'), Status::UNPROCESSABLE_CONTENT, ['errors' => $errors]);
    }
}
