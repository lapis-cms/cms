<?php

declare(strict_types=1);

namespace Lapis\Console;

use Closure;
use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Auth\TwoFactor;
use Lapis\Database\Db;
use SensitiveParameter;
use Tempest\Console\Console;
use Tempest\Console\ConsoleCommand;
use Tempest\Console\ExitCode;

use function filter_var;
use function is_string;
use function strlen;
use function trim;

use const FILTER_VALIDATE_EMAIL;

// @mago-expect lint:cyclomatic-complexity,too-many-methods the user:* commands, each a prompt and one Auth call.
final readonly class UserCommands
{
    /** The console and authentication. */
    public function __construct(
        private Console $console,
        private Auth $auth,
        private Db $db,
        private TwoFactor $twoFactor,
    ) {}

    /** Creates an account (--role=admin|editor, admin by default). */
    #[ConsoleCommand(name: 'user:create', description: 'Creates an account (--role=admin|editor, admin by default)')]
    public function create(?string $email = null, ?string $name = null, #[SensitiveParameter] ?string $password = null, string $role = 'admin'): ExitCode
    {
        $roleCase = Role::tryFrom($role);

        if (null === $roleCase) {
            $this->console->error('The role is admin or editor.');

            return ExitCode::INVALID;
        }

        $email ??= $this->text('E-mail');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->console->error('Invalid e-mail address.');

            return ExitCode::INVALID;
        }

        $taken = $this->db->value('SELECT id FROM users WHERE LOWER(email) = LOWER(?)', [$email]) !== null;

        if ($taken) {
            $this->console->error('This user already exists. Change the password: user:password');

            return ExitCode::INVALID;
        }

        $name ??= $this->text('Name', default: '');
        $password ??= $this->console->password('Password', confirm: true);

        if (! is_string($password) || strlen($password) < 8) {
            $this->console->error('The password must be at least 8 characters.');

            return ExitCode::INVALID;
        }

        $this->auth->createUser($email, $password, $name, $roleCase);
        $this->console->success("User created: {$email} ({$roleCase->value})");

        return ExitCode::SUCCESS;
    }

    /** Sets a new password for an editor. */
    #[ConsoleCommand(name: 'user:password', description: 'Sets a new password for an editor')]
    public function password(?string $email = null, #[SensitiveParameter] ?string $password = null): ExitCode
    {
        $email ??= $this->text('E-mail');
        $password ??= $this->console->password('New password', confirm: true);

        if (! is_string($password) || strlen($password) < 8) {
            $this->console->error('The password must be at least 8 characters.');

            return ExitCode::INVALID;
        }

        $changed = $this->auth->setPassword($email, $password);

        if (! $changed) {
            $this->console->error('No such user.');

            return ExitCode::INVALID;
        }

        $this->console->success('Password updated.');

        return ExitCode::SUCCESS;
    }

    /** Changes the role of an account: user:role <email> <admin|editor>. */
    #[ConsoleCommand(name: 'user:role', description: 'Changes the role of an account: user:role <email> <admin|editor>')]
    public function role(string $email, string $role): ExitCode
    {
        return $this->update(
            $email,
            /** @throws InvalidArgumentException */
            static function (Auth $auth, int $id) use ($role): void {
                $auth->updateUser($id, role: Role::tryFrom($role) ?? throw new InvalidArgumentException('The role is admin or editor.'));
            },
            "Role of {$email}: {$role}",
        );
    }

    /** Disables an account: it cannot sign in, and its sessions end. */
    #[ConsoleCommand(name: 'user:disable', description: 'Disables an account: it cannot sign in, and its sessions end')]
    public function disable(string $email): ExitCode
    {
        return $this->update(
            $email,
            /** @throws InvalidArgumentException */
            static function (Auth $auth, int $id): void {
                $auth->updateUser($id, disabled: true);
            },
            "Disabled: {$email}",
        );
    }

    /** Enables a disabled account again. */
    #[ConsoleCommand(name: 'user:enable', description: 'Enables a disabled account again')]
    public function enable(string $email): ExitCode
    {
        return $this->update(
            $email,
            /** @throws InvalidArgumentException */
            static function (Auth $auth, int $id): void {
                $auth->updateUser($id, disabled: false);
            },
            "Enabled: {$email}",
        );
    }

    /** Turns two-factor sign-in off for an account that lost its authenticator and recovery codes. */
    #[ConsoleCommand(name: 'user:reset-2fa', description: 'Turns two-factor sign-in off for an account that lost its authenticator and recovery codes')]
    public function resetTwoFactor(string $email): ExitCode
    {
        return $this->update(
            $email,
            static function (Auth $_auth, int $id, TwoFactor $twoFactor): void {
                $twoFactor->disable($id, 'two_factor_reset');
            },
            "Two-factor sign-in is off for {$email}: it signs in with the password; set it up again in the editor's Account panel.",
        );
    }

    /** Ends every session of an account (all devices); the password stays. */
    #[ConsoleCommand(name: 'user:sign-out', description: 'Signs an account out everywhere: every session ends, the password stays')]
    public function signOut(string $email): ExitCode
    {
        return $this->update(
            $email,
            /** @throws InvalidArgumentException */
            static function (Auth $auth, int $id): void {
                $auth->signOutEverywhere($id);
            },
            "Signed out everywhere: {$email}",
        );
    }

    /** Lists the accounts with their roles. */
    #[ConsoleCommand(name: 'user:list', description: 'Lists the accounts with their roles')]
    public function list(): void
    {
        foreach ($this->auth->users() as $user) {
            $this->console->keyValue(
                $user['email'],
                trim(
                    $user['role']
                    . ($user['disabled'] ? ' (disabled)' : '')
                    . ($user['two_factor'] ? ' (2FA)' : '')
                    . ' · '
                    . ('' === $user['name'] ? '' : "{$user['name']} · ")
                    . 'last sign-in: '
                    . ($user['last_login_at'] ?? '–'),
                ),
            );
        }
    }

    /** @param \Closure(Auth, int, TwoFactor): void $change */
    private function update(string $email, Closure $change, string $done): ExitCode
    {
        /** @var int|string|null $id */
        $id = $this->db->value('SELECT id FROM users WHERE LOWER(email) = LOWER(?)', [trim($email)]);

        if (null === $id) {
            $this->console->error('No such user.');

            return ExitCode::INVALID;
        }

        try {
            $change($this->auth, (int) $id, $this->twoFactor);
        } catch (InvalidArgumentException $exception) {
            $this->console->error($exception->getMessage());

            return ExitCode::INVALID;
        }

        $this->console->success($done);

        return ExitCode::SUCCESS;
    }

    /** Asks for a text: the answer, '' for none. */
    private function text(string $question, ?string $default = null): string
    {
        $answer = $this->console->ask($question, default: $default);

        return is_string($answer) ? $answer : '';
    }
}
