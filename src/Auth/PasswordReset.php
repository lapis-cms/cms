<?php

declare(strict_types=1);

namespace Lapis\Auth;

use Lapis\Database\Db;
use Lapis\Events\PasswordResetCompleted;
use Lapis\Events\UserChanged;
use SensitiveParameter;
use Tempest\Container\Singleton;
use Tempest\Cryptography\Password\PasswordHasher;

use function base64_encode;
use function bin2hex;
use function hash;
use function random_bytes;
use function rtrim;
use function strlen;
use function strtr;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function trim;

/**
 * One-time password reset tokens. Only a hash is stored; a token is valid
 * for an hour and once. At most 3 requests per hour per account and 10 per IP.
 */
#[Singleton]
final readonly class PasswordReset
{
    /** How long a link is valid, in seconds. */
    public const int LIFETIME = 3600;

    /** How many links an account gets within LIFETIME. */
    public const int MAX_PER_ACCOUNT = 3;

    /** How many links one address may ask for within LIFETIME (for any account, known or not). */
    public const int MAX_PER_IP = 10;

    /** The links' table, and the hasher of the new password. */
    public function __construct(
        private Db $db,
        private PasswordHasher $passwords,
    ) {}

    /** @return array{0: string, 1: array{id: int|string, email: string, name: string}}|null [token, user] or null when there is no such account or too many requests */
    public function create(string $email, string $ip): ?array
    {
        $since = now()->getTimestamp()->getSeconds() - self::LIFETIME;

        $fromIp = (int) $this->db->value('SELECT COUNT(*) FROM password_resets WHERE ip = ? AND created_at > ?', [$ip, $since]);

        if ($fromIp >= self::MAX_PER_IP) {
            return null;
        }

        // A disabled account gets no link either (and looks like an unknown one).
        /** @var array{id: int|string, email: string, name: string}|null $user */
        $user = $this->db->first('SELECT id, email, name FROM users WHERE LOWER(email) = LOWER(?) AND disabled_at IS NULL', [trim($email)]);

        // Count unknown addresses too, so probing many addresses runs into the IP limit.
        if (null === $user) {
            $this->db->insert('password_resets', [
                'token_hash' => 'none:' . bin2hex(random_bytes(16)),
                'user_id' => 0,
                'ip' => $ip,
                'created_at' => now()->getTimestamp()->getSeconds(),
            ]);

            return null;
        }

        $forUser = (int) $this->db->value('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > ?', [$user['id'], $since]);

        if ($forUser >= self::MAX_PER_ACCOUNT) {
            return null;
        }

        $token = rtrim(strtr(base64_encode(random_bytes(32)), from: '+/', to: '-_'), characters: '=');
        $this->db->insert('password_resets', ['token_hash' => self::hash($token), 'user_id' => $user['id'], 'ip' => $ip, 'created_at' => now()->getTimestamp()->getSeconds()]);
        $this->db->run('DELETE FROM password_resets WHERE created_at < ?', [now()->getTimestamp()->getSeconds() - 86_400]);

        return [$token, $user];
    }

    /**
     * The user a valid token belongs to, or null.
     *
     * @return array{id: int|string, email: string}|null
     */
    public function find(#[SensitiveParameter] string $token): ?array
    {
        if ('' === $token || strlen($token) > 100) {
            return null;
        }

        /** @var array{id: int|string, email: string}|null */
        return $this->db->first(
            'SELECT u.id, u.email FROM password_resets r JOIN users u ON u.id = r.user_id WHERE r.token_hash = ? AND r.created_at > ? AND u.disabled_at IS NULL',
            [self::hash($token), now()->getTimestamp()->getSeconds() - self::LIFETIME],
        );
    }

    /** Sets the new password and uses up every token of the user. */
    public function reset(#[SensitiveParameter] string $token, #[SensitiveParameter] string $password, ?string $ip = null): bool
    {
        $user = $this->find($token);

        if (null === $user) {
            return false;
        }

        $this->db->transaction(function () use ($user, $password): void {
            $this->db->update('users', ['password' => $this->passwords->hash($password), 'password_changed_at' => now()->getTimestamp()->getSeconds()], 'id = ?', [$user['id']]);
            $this->db->run('DELETE FROM password_resets WHERE user_id = ?', [$user['id']]);
        });
        event(new UserChanged((int) $user['id'], $user['email'], 'password'));
        event(new PasswordResetCompleted((int) $user['id'], $user['email'], $ip));

        return true;
    }

    /** What is stored of a token: its SHA-256, never the token. */
    private static function hash(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }
}
