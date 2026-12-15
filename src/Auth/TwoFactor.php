<?php

declare(strict_types=1);

namespace Lapis\Auth;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\UserChanged;
use Lapis\LapisConfig;
use Lapis\Settings\Settings;
use Lapis\Support\QrCode;
use SensitiveParameter;
use Tempest\Container\Singleton;
use Tempest\Cryptography\Encryption\Encrypter;
use Tempest\Cryptography\Signing\Signer;

use function bin2hex;
use function is_string;
use function preg_replace;
use function random_bytes;
use function random_int;
use function strlen;
use function strtoupper;
use function substr;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

/**
 * The second sign-in factor of an account: an authenticator app's TOTP code (RFC 6238), and ten single-use
 * recovery codes for a lost phone. Rows of `user_factors` have a `type`, so a passkey can sit beside the TOTP
 * one later without a new table.
 *
 * The secret is encrypted with SIGNING_KEY; a recovery code is kept as a keyed hash (the code itself is
 * shown once). A TOTP code works once: the step of the last one used is kept, and an older or the same step is refused.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods the account's second factor: set up, confirm, verify, recovery codes and turning it off share the tables and the keys.
final readonly class TwoFactor
{
    /** The factor type of an authenticator app. */
    public const string TOTP = 'totp';

    /** How many recovery codes an account gets. */
    public const int RECOVERY_CODES = 10;

    /** Recovery codes use these characters: no 0/O or 1/I to mix up. */
    private const string CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /** The database, the secret's encryption, the key recovery codes are hashed with, and the issuer's name (the site's). */
    public function __construct(
        private Db $db,
        private Encrypter $encrypter,
        private Signer $signer,
        private LapisConfig $config,
        private Settings $settings,
    ) {}

    /** Whether the account asks for a code at sign-in: an authenticator was set up and confirmed. */
    public function enabled(int $userId): bool
    {
        return null !== $this->factor($userId, confirmed: true);
    }

    /** How many recovery codes are still unused. */
    public function remainingRecoveryCodes(int $userId): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }

    /** The name an authenticator app lists the account under: `twoFactorIssuer`, else the site's name, else Lapis. */
    public function issuer(): string
    {
        /** @var mixed $name */
        $name = $this->config->twoFactorIssuer ?? $this->settings->get('site_name', '');

        return is_string($name) && '' !== trim($name) ? trim($name) : 'Lapis';
    }

    /**
     * Starts (or restarts) the setup: a new secret, not yet asking for a code at sign-in.
     *
     * @return array{secret: string, uri: string, svg: string}
     *
     * @throws InvalidArgumentException already on, or no such user
     */
    public function setup(int $userId): array
    {
        $enabled = $this->enabled($userId);

        if ($enabled) {
            throw new InvalidArgumentException(translate('lapis.auth.two_factor_already_on'));
        }

        /** @var string|null $email */
        $email = $this->db->value('SELECT email FROM users WHERE id = ?', [$userId]);

        if (null === $email) {
            throw new InvalidArgumentException(translate('lapis.auth.no_such_user'));
        }

        $this->db->run('DELETE FROM user_factors WHERE user_id = ? AND type = ?', [$userId, self::TOTP]);

        $secret = Totp::generateSecret();
        $this->db->insert('user_factors', [
            'user_id' => $userId,
            'type' => self::TOTP,
            'secret' => $this->encrypter->encrypt($secret)->serialize(),
            'created_at' => Db::now(),
        ]);

        $uri = Totp::uri($secret, $email, $this->issuer());

        return ['secret' => $secret, 'uri' => $uri, 'svg' => QrCode::svg($uri, translate('lapis.auth.two_factor_qr_label'))];
    }

    /**
     * Turns it on when the code from the app is right: the recovery codes (shown once); null for a wrong code.
     *
     * @return list<string>|null
     */
    public function confirm(int $userId, #[SensitiveParameter] string $code): ?array
    {
        $pending = $this->factor($userId, confirmed: false);

        if (null === $pending) {
            return null;
        }

        $step = Totp::verify($this->secret($pending), $code, now()->getTimestamp()->getSeconds());

        if (null === $step) {
            return null;
        }

        $this->db->update('user_factors', ['confirmed_at' => Db::now(), 'last_used_step' => $step], 'id = ?', [$pending['id']]);
        $this->changed($userId, 'two_factor_enabled');

        return $this->newRecoveryCodes($userId);
    }

    /** Whether the code is the app's current one, and not used before (for a second sign-in step or to confirm a sensitive action). */
    public function verify(int $userId, #[SensitiveParameter] string $code): bool
    {
        $factor = $this->factor($userId, confirmed: true);

        if (null === $factor) {
            return false;
        }

        $step = Totp::verify($this->secret($factor), $code, now()->getTimestamp()->getSeconds(), after: $factor['last_used_step'] ?? -1);

        if (null === $step) {
            return false;
        }

        // shortcut: two requests with the same fresh code at the same instant could both pass; the attacker needs the password and the code already, so nothing is gained, upgrade with a row lock if codes ever protect more.
        $this->db->update('user_factors', ['last_used_step' => $step], 'id = ? AND (last_used_step IS NULL OR last_used_step < ?)', [$factor['id'], $step]);

        return true;
    }

    /** Whether the code is an unused recovery code; it is used up. */
    public function useRecoveryCode(int $userId, #[SensitiveParameter] string $code): bool
    {
        $normalized = self::normalizeRecoveryCode($code);

        if (8 !== strlen($normalized)) {
            return false;
        }

        /** @var int|string|null $id */
        $id = $this->db->value('SELECT id FROM user_recovery_codes WHERE user_id = ? AND code_hash = ? AND used_at IS NULL', [$userId, $this->hash($normalized)]);

        if (null === $id) {
            return false;
        }

        // A mark nobody else can guess: of two requests with the same code, only the one whose mark is stored wins.
        $mark = Db::now() . ' ' . bin2hex(random_bytes(6));
        $this->db->update('user_recovery_codes', ['used_at' => $mark], 'id = ? AND used_at IS NULL', [$id]);

        return $this->db->value('SELECT used_at FROM user_recovery_codes WHERE id = ?', [$id]) === $mark;
    }

    /**
     * Replaces the recovery codes with new ones (shown once).
     *
     * @return list<string>
     *
     * @throws InvalidArgumentException two-factor is not on
     */
    public function regenerateRecoveryCodes(int $userId): array
    {
        $enabled = $this->enabled($userId);

        if (! $enabled) {
            throw new InvalidArgumentException(translate('lapis.auth.two_factor_not_on'));
        }

        $this->changed($userId, 'two_factor_recovery');

        return $this->newRecoveryCodes($userId);
    }

    /** Turns it off and forgets the secret and the recovery codes: whether it was on (or half set up). */
    public function disable(int $userId, string $change = 'two_factor_disabled'): bool
    {
        $was = null !== $this->factor($userId, confirmed: null);
        $this->db->run('DELETE FROM user_factors WHERE user_id = ?', [$userId]);
        $this->db->run('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);

        if ($was) {
            $this->changed($userId, $change);
        }

        return $was;
    }

    /** A recovery code as typed: upper case, without dashes and spaces. */
    public static function normalizeRecoveryCode(#[SensitiveParameter] string $code): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', replacement: '', subject: strtoupper($code));
    }

    /**
     * Makes the codes, keeps their hashes, gives them as XXXX-XXXX.
     *
     * @return list<string>
     */
    private function newRecoveryCodes(int $userId): array
    {
        $this->db->run('DELETE FROM user_recovery_codes WHERE user_id = ?', [$userId]);
        $codes = [];

        for ($i = 0; $i < self::RECOVERY_CODES; $i++) {
            $raw = '';

            for ($c = 0; $c < 8; $c++) {
                $raw .= self::CODE_ALPHABET[random_int(0, max: 31)];
            }

            $this->db->insert('user_recovery_codes', ['user_id' => $userId, 'code_hash' => $this->hash($raw)]);
            $codes[] = substr($raw, offset: 0, length: 4) . '-' . substr($raw, offset: 4);
        }

        return $codes;
    }

    /** A recovery code's keyed hash: a stolen database alone does not let anyone try codes offline. */
    private function hash(#[SensitiveParameter] string $normalized): string
    {
        return $this->signer->sign("lapis-recovery|{$normalized}")->value;
    }

    /**
     * The user's TOTP factor: only a confirmed one, only an unconfirmed one, or either (null).
     *
     * @return array{id: int, secret: string, last_used_step: ?int}|null
     */
    private function factor(int $userId, ?bool $confirmed): ?array
    {
        $state = match ($confirmed) {
            true => ' AND confirmed_at IS NOT NULL',
            false => ' AND confirmed_at IS NULL',
            null => '',
        };
        /** @var array{id: int|string, secret: string, last_used_step: int|string|null}|null $row */
        $row = $this->db->first("SELECT id, secret, last_used_step FROM user_factors WHERE user_id = ? AND type = ?{$state}", [$userId, self::TOTP]);

        return (
            null === $row ? null : ['id' => (int) $row['id'], 'secret' => $row['secret'], 'last_used_step' => null === $row['last_used_step'] ? null : (int) $row['last_used_step']]
        );
    }

    /** @param array{id: int, secret: string, last_used_step: ?int} $factor */
    private function secret(array $factor): string
    {
        return $this->encrypter->decrypt($factor['secret']);
    }

    /** Tells the audit log. */
    private function changed(int $userId, string $change): void
    {
        /** @var mixed $email */
        $email = $this->db->value('SELECT email FROM users WHERE id = ?', [$userId]);

        if (is_string($email)) {
            event(new UserChanged($userId, $email, $change));
        }
    }
}
