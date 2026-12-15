<?php

declare(strict_types=1);

namespace Lapis\Auth;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\SignedIn;
use Lapis\Events\SignedOut;
use Lapis\Events\SignInFailed;
use Lapis\Events\SignInLockedOut;
use Lapis\Events\UserChanged;
use Lapis\Http\IpAllowList;
use Lapis\LapisConfig;
use SensitiveParameter;
use Tempest\Auth\Authentication\Authenticator;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Tempest\Cryptography\Password\PasswordHasher;
use Tempest\Cryptography\Timelock;
use Tempest\DateTime\Duration;
use Tempest\Http\Request;
use Tempest\Http\Session\Session;
use Throwable;

use function array_filter;
use function array_key_exists;
use function bin2hex;
use function hash_equals;
use function is_array;
use function is_string;
use function mb_strtolower;
use function random_bytes;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

/**
 * Session based authentication for editors.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the session's sign-in: user, role, CSRF token, edit mode, throttling and user management share the session and the timelock.
final class Auth
{
    /** The session key of the CSRF token. */
    private const string CSRF = 'lapis.token';
    /** The session key of edit mode (on unless turned off). */
    private const string EDIT_MODE = 'lapis.edit';
    /** The session key of when the session signed in: older than a password change or a "sign out everywhere", it is signed out. */
    private const string SINCE = 'lapis.since';
    /** The session key of a sign-in waiting for its second factor: user id, redirect and the time of the password check. */
    private const string PENDING = 'lapis.2fa';
    /** Seconds a password-checked sign-in waits for its code. */
    public const int CHALLENGE_SECONDS = 300;
    /** Failed logins allowed per IP + e-mail within WINDOW seconds. */
    public const int MAX_PER_ACCOUNT = 5;
    /** Failed logins allowed per IP overall, within WINDOW seconds. */
    public const int MAX_PER_IP = 20;
    /** The seconds a failed login counts against the limits. */
    public const int WINDOW = 900;

    /** @var array{id: int, email: string, name: string, role: string}|null */
    private ?array $user = null;
    /** Whether user() has read the signed-in user in this request. */
    private bool $resolved = false;

    /** How long every sign-in check takes, right or wrong: no probing by timing. */
    private const int CHECK_MILLISECONDS = 300;

    /** The database, the container (for the session, resolved lazily), the password hasher and the timelock of sign-in checks. */
    public function __construct(
        private readonly Db $db,
        private readonly Container $container,
        private readonly PasswordHasher $passwords,
        private readonly Timelock $timelock,
    ) {}

    /** Resolved lazily, like the session: it needs the encryption key, which console commands that only list users do not. */
    private TwoFactor $twoFactor {
        get => $this->container->get(TwoFactor::class);
    }

    /** Resolved lazily: console commands use Auth without an HTTP session. */
    private Session $session {
        get => $this->container->get(Session::class);
    }

    /** Tempest's SessionAuthenticator: who is signed in (a Lapis\Auth\User). */
    private Authenticator $authenticator {
        get => $this->container->get(Authenticator::class);
    }

    /** Whether someone is signed in. */
    public function check(): bool
    {
        return $this->user() !== null;
    }

    /** @return array{id: int, email: string, name: string, role: string}|null */
    public function user(): ?array
    {
        if (! $this->resolved) {
            $this->resolved = true;
            $this->user = null; // read again: whatever was here may be disabled by now
            $current = $this->authenticator->current();
            // Fresh from the database, not the authenticator's copy: a disabled account or a
            // password changed since must count at once (in a long-running worker too).
            $user = $current instanceof User ? User::findById($current->id) : null;

            // A password change (e.g. a reset) signs out every older session; a disabled account every session.
            $since = (int) $this->session->get(self::SINCE, 0);

            if ($user instanceof User && null === $user->disabled_at && (null === $user->password_changed_at || $since >= $user->password_changed_at)) {
                $this->user = [
                    'id' => (int) $user->id->value,
                    'email' => $user->email,
                    'name' => $user->displayName(),
                    'role' => $user->role()->value,
                ];
            }
        }

        // Outside the editor's IP allow-list nobody counts as signed in (no editor chrome on public pages).
        $blocked = null !== $this->user && ! $this->ipAllowed();

        return $blocked ? null : $this->user;
    }

    /** Whether the current request's client may use the editor (always true in the console). */
    private function ipAllowed(): bool
    {
        $config = $this->container->get(LapisConfig::class);

        $hasRequest = $this->container->has(Request::class);

        return ! $hasRequest || IpAllowList::allows($config->editorAllowedIps, $this->container->get(Request::class)->ip);
    }

    /** The signed-in user's id, null for a guest. */
    public function id(): ?int
    {
        return $this->user()['id'] ?? null;
    }

    /** The signed-in user's role, null for a guest. */
    public function role(): ?Role
    {
        $user = $this->user();

        return null === $user ? null : Role::tryFrom($user['role']);
    }

    /** Whether the signed-in user may do this: 'settings', 'users', 'redirects', 'log' are admin only. */
    public function can(string $ability): bool
    {
        return $this->role()?->can($ability) ?? false;
    }

    /**
     * Which login throttle limit currently blocks this IP/e-mail ('ip', 'account'), or null when allowed.
     * Stored in the database, so a fresh session or cookie does not reset it.
     */
    public function throttleScope(?string $ip, string $email): ?string
    {
        $since = now()->getTimestamp()->getSeconds() - self::WINDOW;
        $ip ??= 'unknown';

        $perIp = (int) $this->db->value('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND at > ?', [$ip, $since]);

        if ($perIp >= self::MAX_PER_IP) {
            return 'ip';
        }

        $perAccount = (int) $this->db->value(
            'SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND email = ? AND at > ?',
            [$ip, self::normalizeEmail($email), $since],
        );

        return $perAccount >= self::MAX_PER_ACCOUNT ? 'account' : null;
    }

    /**
     * Too many failed attempts from this IP (for this e-mail, or overall)?
     * Stored in the database, so a fresh session or cookie does not reset it.
     */
    public function throttled(?string $ip, string $email): bool
    {
        return null !== $this->throttleScope($ip, $email);
    }

    /** Records a login lockout event when throttling blocks an attempt. */
    public function reportLockout(string $email, ?string $ip = null, string $scope = 'account'): void
    {
        event(new SignInLockedOut(self::normalizeEmail($email), $ip, $scope));
    }

    /**
     * Signs in with e-mail and password, throttled per IP and per account, in constant time: whether
     * it signed in. An account with two-factor on is not signed in by its password alone: false, and
     * challenge() holds the sign-in that waits for its code (completeChallenge()).
     */
    public function attempt(
        string $email,
        #[SensitiveParameter]
        string $password,
        ?string $ip = null,
        ?string $userAgent = null,
        string $redirect = '/',
    ): bool {
        $this->session->remove(self::PENDING);
        $scope = $this->throttleScope($ip, $email);

        if (null !== $scope) {
            $this->reportLockout($email, $ip, $scope);

            return false;
        }

        // A disabled account fails like a wrong password (no account probing). An unknown
        // address still checks a password hash, and the whole check takes the same time
        // whatever the answer (Tempest's Timelock).
        $check = $this->timelock->invoke(
            /** @return array{0: array{id: int|string, email: string, password: string, disabled_at: ?string}|null, 1: bool} */
            function () use ($email, $password): array {
                /** @var array{id: int|string, email: string, password: string, disabled_at: ?string}|null $row */
                $row = $this->db->first('SELECT id, email, password, disabled_at FROM users WHERE LOWER(email) = LOWER(?)', [trim($email)]);

                return [$row, $this->passwords->verify($password, $row['password'] ?? $this->dummyHash())];
            },
            Duration::milliseconds(self::CHECK_MILLISECONDS),
        );
        [$row, $valid] = $check;

        if (null === $row || null !== $row['disabled_at'] || ! $valid) {
            $this->fail($ip, $email);
            event(new SignInFailed(self::normalizeEmail($email), $ip));

            return false;
        }

        // A hash made with other settings (algorithm, cost) is made again on sign-in.
        $needsRehash = $this->passwords->needsRehash($row['password']);

        if ($needsRehash) {
            $this->db->update('users', ['password' => $this->passwords->hash($password)], 'id = ?', [$row['id']]);
        }

        $this->db->run('DELETE FROM login_attempts WHERE ip = ? AND email = ?', [$ip ?? 'unknown', self::normalizeEmail($email)]);

        $user = User::get((int) $row['id']);

        if (null === $user) {
            return false; // deleted in the meantime
        }

        $asksForCode = $this->twoFactor->enabled((int) $row['id']);

        if ($asksForCode) {
            $this->session->set(self::PENDING, ['id' => (int) $row['id'], 'at' => now()->getTimestamp()->getSeconds(), 'redirect' => $redirect]);

            return false;
        }

        $this->finish($user, $ip, $userAgent);

        return true;
    }

    /**
     * The sign-in that passed the password and waits for its second factor, null when there is none (or it is older than CHALLENGE_SECONDS).
     *
     * @return array{id: int, email: string, redirect: string}|null
     */
    public function challenge(): ?array
    {
        /** @var mixed $pending */
        $pending = $this->session->get(self::PENDING);

        if (! is_array($pending) || ! array_key_exists('id', $pending) || ! array_key_exists('at', $pending) || ! array_key_exists('redirect', $pending)) {
            return null;
        }

        $id = (int) $pending['id'];
        $fresh = (now()->getTimestamp()->getSeconds() - (int) $pending['at']) <= self::CHALLENGE_SECONDS;
        /** @var array{email: string, disabled_at: ?string}|null $row */
        $row = $fresh ? $this->db->first('SELECT email, disabled_at FROM users WHERE id = ?', [$id]) : null;

        if (null === $row || null !== $row['disabled_at']) {
            $this->session->remove(self::PENDING);

            return null;
        }

        return ['id' => $id, 'email' => $row['email'], 'redirect' => (string) $pending['redirect']];
    }

    /** Whether the second-factor step is throttled: by IP and account like the password, and by account alone across IPs (a code has only a million values). */
    public function twoFactorThrottled(?string $ip, string $email): bool
    {
        $key = self::factorKey($email);
        $perAccount = (int) $this->db->value('SELECT COUNT(*) FROM login_attempts WHERE email = ? AND at > ?', [$key, now()->getTimestamp()->getSeconds() - self::WINDOW]);

        $perIp = $this->throttled($ip, $key);

        return $perIp || $perAccount >= (2 * self::MAX_PER_ACCOUNT);
    }

    /** Counts a wrong code of the signed-in user (the setup's first code) against the second-factor throttle. */
    public function recordTwoFactorFailure(?string $ip = null): void
    {
        $this->fail($ip, self::factorKey($this->user()['email'] ?? ''));
    }

    /** Whether confirmIdentity() would refuse for too many wrong answers: the password's limit, or the code's when no password is given. */
    public function identityThrottled(#[SensitiveParameter] string $password, ?string $ip = null): bool
    {
        $email = $this->user()['email'] ?? '';

        return '' === $password ? $this->twoFactorThrottled($ip, $email) : $this->throttled($ip, $email);
    }

    /**
     * Gives the waiting sign-in its second factor, an authenticator code or a recovery code, and signs in: whether it was right.
     * A wrong one counts against the throttle (twoFactorThrottled() first).
     */
    // @mago-expect lint:no-boolean-flag-parameter which factor the code is: an authenticator's or a recovery code.
    public function completeChallenge(#[SensitiveParameter] string $code, bool $recovery, ?string $ip = null, ?string $userAgent = null): bool
    {
        $challenge = $this->challenge();

        if (null === $challenge) {
            return false;
        }

        $user = User::get($challenge['id']);
        $right = null !== $user && ($recovery ? $this->twoFactor->useRecoveryCode($challenge['id'], $code) : $this->twoFactor->verify($challenge['id'], $code));

        if (! $right) {
            $this->fail($ip, self::factorKey($challenge['email']));

            return false;
        }

        $this->db->run('DELETE FROM login_attempts WHERE ip = ? AND email = ?', [$ip ?? 'unknown', self::factorKey($challenge['email'])]);
        $this->finish($user, $ip, $userAgent);

        return true;
    }

    /**
     * Whether the signed-in user knows their password, or has the current authenticator code: asked before
     * turning two-factor off or making new recovery codes. Wrong answers are throttled like sign-in's.
     */
    public function confirmIdentity(#[SensitiveParameter] string $password, #[SensitiveParameter] string $code, ?string $ip = null): bool
    {
        $current = $this->user();

        if (null === $current) {
            return false;
        }

        $byCode = '' === $password;

        $limited = $this->identityThrottled($password, $ip);

        if ($limited) {
            return false;
        }

        $key = $byCode ? self::factorKey($current['email']) : $current['email'];

        /** @var string|null $hash */
        $hash = $this->db->value('SELECT password FROM users WHERE id = ?', [$current['id']]);
        $right = $byCode ? $this->twoFactor->verify($current['id'], $code) : null !== $hash && $this->passwords->verify($password, $hash);

        if (! $right) {
            $this->fail($ip, $key);
        }

        return $right;
    }

    /**
     * Signs a user in without a password (tests, impersonation tools).
     *
     * @throws InvalidArgumentException no such user
     */
    public function loginAs(int $id): void
    {
        $this->start(User::get($id) ?? throw new InvalidArgumentException(translate('lapis.auth.no_such_user')));
    }

    /** Tempest's authenticator empties the whole session and gives it a new id. */
    public function logout(?string $ip = null): void
    {
        try {
            $user = $this->user();
        } catch (Throwable) {
            $user = null;
        }

        $this->authenticator->deauthenticate();
        $this->user = null;
        $this->resolved = true;

        if (null !== $user) {
            event(new SignedOut($user['id'], $user['email'], $ip));
        }
    }

    /** Counts a failed attempt (the key is an e-mail address, or a factor's: factorKey()) and forgets old ones. */
    private function fail(?string $ip, string $key): void
    {
        $this->db->insert('login_attempts', ['ip' => $ip ?? 'unknown', 'email' => self::normalizeEmail($key), 'at' => now()->getTimestamp()->getSeconds()]);
        $this->db->run('DELETE FROM login_attempts WHERE at < ?', [now()->getTimestamp()->getSeconds() - 86_400]);
    }

    /** The throttle key of an account's second factor (kept apart from its password's). */
    private static function factorKey(string $email): string
    {
        return '2fa:' . self::normalizeEmail($email);
    }

    /** Every step done: the user is signed in. */
    private function finish(User $user, ?string $ip = null, ?string $userAgent = null): void
    {
        $this->db->update('users', ['last_login_at' => Db::now()], 'id = ?', [$user->id->value]);
        $this->start($user);
        event(new SignedIn((int) $user->id->value, $user->email, $ip, $userAgent));
    }

    /** A signed-in session: Tempest's authenticator, then what the editor needs. */
    private function start(User $user): void
    {
        $this->session->remove(self::PENDING);
        $this->authenticator->authenticate($user);
        $this->session->set(self::SINCE, now()->getTimestamp()->getSeconds());
        $this->session->set(self::CSRF, bin2hex(random_bytes(24)));
        $this->session->set(self::EDIT_MODE, true);
        $this->resolved = false;
    }

    /** CSRF token for the editor API (sent as X-Lapis-Token header). */
    public function token(): string
    {
        /** @var mixed $token */
        $token = $this->session->get(self::CSRF);

        if (is_string($token)) {
            return $token;
        }

        $token = bin2hex(random_bytes(24));
        $this->session->set(self::CSRF, $token);

        return $token;
    }

    /** Whether the token is the session's CSRF token. */
    public function verifyToken(#[SensitiveParameter] ?string $token): bool
    {
        /** @var mixed $expected */
        $expected = $this->session->get(self::CSRF);

        return is_string($expected) && is_string($token) && hash_equals($expected, $token);
    }

    /** Whether the signed-in editor sees the page editable. */
    public function editMode(): bool
    {
        return $this->check() && false !== $this->session->get(self::EDIT_MODE, true);
    }

    /** Turns edit mode on or off for this session. */
    public function setEditMode(bool $on): void
    {
        $this->session->set(self::EDIT_MODE, $on);
    }

    /** A hash of no one's password, so an unknown address costs a check too. */
    private function dummyHash(): string
    {
        static $hash = null;

        return $hash ??= $this->passwords->hash(bin2hex(random_bytes(8)));
    }

    /** An e-mail address as stored: trimmed, lower case. */
    private static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Creates a user with a hashed password: the new id. */
    public function createUser(string $email, #[SensitiveParameter] string $password, string $name = '', Role $role = Role::Admin): int
    {
        $id = $this->db->insert('users', [
            'email' => self::normalizeEmail($email),
            'name' => $name,
            'password' => $this->passwords->hash($password),
            'role' => $role->value,
            'created_at' => Db::now(),
        ]);
        event(new UserChanged($id, self::normalizeEmail($email), 'created', $role->value));

        return $id;
    }

    /** @return list<array{id: int, email: string, name: string, role: string, disabled: bool, two_factor: bool, last_login_at: ?string, created_at: string}> */
    public function users(): array
    {
        /** @var list<array{id: int|string, email: string, name: string, role: string, disabled_at: ?string, two_factor: int|string, last_login_at: ?string, created_at: string}> $rows */
        $rows = $this->db->all(
            'SELECT id, email, name, role, disabled_at, last_login_at, created_at, '
            . '(SELECT COUNT(*) FROM user_factors WHERE user_factors.user_id = users.id AND confirmed_at IS NOT NULL) AS two_factor '
            . 'FROM users ORDER BY LOWER(email)',
        );

        $users = [];

        foreach ($rows as $u) {
            $users[] = [
                'id' => (int) $u['id'],
                'email' => $u['email'],
                'name' => $u['name'],
                'role' => $u['role'],
                'disabled' => null !== $u['disabled_at'],
                'two_factor' => (int) $u['two_factor'] > 0,
                'last_login_at' => $u['last_login_at'],
                'created_at' => $u['created_at'],
            ];
        }

        return $users;
    }

    /**
     * Changes a user's role or disables/enables the account. Refuses to leave
     * the site without an active admin.
     *
     * @throws InvalidArgumentException
     */
    public function updateUser(int $id, ?Role $role = null, ?bool $disabled = null, ?string $name = null): void
    {
        $user = $this->account($id);
        $losesAdmin = $user['role'] === Role::Admin->value && null === $user['disabled_at'] && (null !== $role && Role::Admin !== $role || true === $disabled);

        $lastAdmin = $losesAdmin && $this->activeAdmins() <= 1;

        if ($lastAdmin) {
            throw new InvalidArgumentException(translate('lapis.auth.site_needs_at_least_one'));
        }

        $changes = array_filter(
            [
                'role' => $role?->value,
                'name' => $name,
            ],
            static fn (?string $v): bool => null !== $v,
        );

        if (null !== $disabled) {
            $changes['disabled_at'] = $disabled ? Db::now() : null;
        }

        if ([] !== $changes) {
            $this->db->update('users', $changes, 'id = ?', [$id]);
        }

        if (null !== $role && $role->value !== $user['role']) {
            event(new UserChanged($id, $user['email'], 'role', $role->value));
        }

        if (null !== $disabled && $disabled !== (null !== $user['disabled_at'])) {
            event(new UserChanged($id, $user['email'], $disabled ? 'disabled' : 'enabled'));
        }

        $this->resolved = false;
    }

    /** @throws InvalidArgumentException */
    public function deleteUser(int $id): void
    {
        $user = $this->account($id);

        $lastAdmin = $user['role'] === Role::Admin->value && null === $user['disabled_at'] && $this->activeAdmins() <= 1;

        if ($lastAdmin) {
            throw new InvalidArgumentException(translate('lapis.auth.site_needs_at_least_one'));
        }

        $this->db->run('DELETE FROM users WHERE id = ?', [$id]);
        $this->db->run('DELETE FROM password_resets WHERE user_id = ?', [$id]);
        $this->db->run('DELETE FROM user_factors WHERE user_id = ?', [$id]);
        $this->db->run('DELETE FROM user_recovery_codes WHERE user_id = ?', [$id]);
        $this->resolved = false;
        event(new UserChanged($id, $user['email'], 'deleted'));
    }

    /**
     * @return array{email: string, role: string, disabled_at: ?string}
     *
     * @throws InvalidArgumentException no such user
     */
    private function account(int $id): array
    {
        /** @var array{email: string, role: string, disabled_at: ?string}|null $user */
        $user = $this->db->first('SELECT email, role, disabled_at FROM users WHERE id = ?', [$id]);

        return $user ?? throw new InvalidArgumentException(translate('lapis.auth.no_such_user'));
    }

    /** How many admins can sign in (not disabled). */
    private function activeAdmins(): int
    {
        return (int) $this->db->value("SELECT COUNT(*) FROM users WHERE role = 'admin' AND disabled_at IS NULL");
    }

    /**
     * Signs a user out everywhere: every session older than now ends (the password_changed_at
     * cut-off, as after a password change). With $keepCurrent the signed-in user's own session
     * continues with a new id and token, so only their other devices are signed out.
     *
     * @throws InvalidArgumentException no such user
     */
    public function signOutEverywhere(int $userId, bool $keepCurrent = false): void
    {
        $account = $this->account($userId);
        $keep = $keepCurrent && $this->id() === $userId;

        $this->db->update('users', ['password_changed_at' => now()->getTimestamp()->getSeconds()], 'id = ?', [$userId]);
        event(new UserChanged($userId, $account['email'], 'sessions_revoked'));

        $user = $keep ? User::get($userId) : null;

        if ($user instanceof User) {
            $this->start($user);

            return;
        }

        $this->resolved = false;
    }

    /** Sets a user's password, signing out their other sessions: false for an unknown address. */
    public function setPassword(string $email, #[SensitiveParameter] string $password): bool
    {
        /** @var int|string|null $id */
        $id = $this->db->value('SELECT id FROM users WHERE LOWER(email) = LOWER(?)', [trim($email)]);

        if (null === $id) {
            return false;
        }

        $this->db->update('users', ['password' => $this->passwords->hash($password), 'password_changed_at' => now()->getTimestamp()->getSeconds()], 'id = ?', [$id]);
        $this->db->run('DELETE FROM password_resets WHERE user_id = ?', [$id]);
        event(new UserChanged((int) $id, self::normalizeEmail($email), 'password'));

        return true;
    }
}
