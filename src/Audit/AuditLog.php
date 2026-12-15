<?php

declare(strict_types=1);

namespace Lapis\Audit;

use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Tempest\Container\Singleton;
use Tempest\Support\Ip\IpAddress;
use Throwable;

use function array_push;
use function fopen;
use function fputcsv;
use function fwrite;
use function gmdate;
use function implode;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function preg_match;
use function rewind;
use function stream_get_contents;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;

use const JSON_PRETTY_PRINT;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_SAPI;

/**
 * Who did what and when: publishing, pages, settings, media, data, users,
 * sign-ins. Filled from Lapis events (AuditLogger); read in the editor's Log
 * panel (admins). Kept for auditLogDays (lapis.config.php).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the audit log's operations: record, list with filters, CSV/JSON export, prune, new-IP check, and actor lookup.
final readonly class AuditLog
{
    /** The log's table, the configuration (how long it is kept) and who is signed in. */
    public function __construct(
        private Db $db,
        private Auth $auth,
        private LapisConfig $config,
    ) {}

    /**
     * @param string $action e.g. 'published', 'page.updated', 'user.role'
     * @param string $subject what it was about, for people (a page title, a file name, an e-mail)
     * @param array<string, mixed> $detail
     */
    public function record(string $action, string $subject = '', ?string $url = null, array $detail = [], ?int $userId = null): void
    {
        $this->write($this->who($userId), $action, $subject, $url, $detail);
    }

    /**
     * Records an unauthenticated event (failed sign-in, lockout, password reset request) without attributing a session or CLI actor.
     *
     * @param array<string, mixed> $detail
     */
    public function recordUnauthenticated(string $action, string $subject = '', array $detail = []): void
    {
        $this->write([null, ''], $action, $subject, url: null, detail: $detail);
    }

    /**
     * @param array{0: ?int, 1: string} $actor
     * @param array<string, mixed> $detail
     */
    private function write(array $actor, string $action, string $subject, ?string $url, array $detail): void
    {
        [$userId, $userName] = $actor;

        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'user_name' => $userName,
            'action' => $action,
            'subject' => mb_substr($subject, start: 0, length: 300),
            'url' => $url,
            'detail' => [] === $detail ? null : json_encode($detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'created_at' => Db::now(),
        ]);
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function list(?int $userId = null, ?string $action = null, int $limit = 50, int $offset = 0): array
    {
        [$sql, $bindings] = $this->where($userId, $action);
        /** @var list<array{id: int|string, user_id: int|string|null, user_name: string, action: string, subject: string, url: ?string, detail: ?string, created_at: string}> $rows */
        $rows = $this->db->all(
            "SELECT id, user_id, user_name, action, subject, url, detail, created_at FROM audit_log{$sql} ORDER BY id DESC"
                . $this->db->limit(max(1, min($limit, 200)), max(0, $offset)),
            $bindings,
        );
        $items = [];

        foreach ($rows as $row) {
            $items[] = self::hydrate($row);
        }

        return [
            'items' => $items,
            'total' => (int) $this->db->value("SELECT COUNT(*) FROM audit_log{$sql}", $bindings),
        ];
    }

    /** CSV for spreadsheets: UTF-8 with BOM, semicolons, formula-injection neutralized. */
    public function csv(?int $userId = null, ?string $action = null, ?string $from = null, ?string $to = null): string
    {
        [$sql, $bindings] = $this->where($userId, $action, $from, $to);
        $out = fopen('php://temp', mode: 'r+');
        fwrite($out, data: "\xEF\xBB\xBF");
        fputcsv(
            $out,
            [
                translate('lapis.audit.time_utc'),
                translate('lapis.audit.user'),
                translate('lapis.audit.action'),
                translate('lapis.audit.subject'),
                translate('lapis.audit.url'),
                translate('lapis.audit.detail'),
            ],
            separator: ';',
            enclosure: '"',
            escape: '',
        );

        /** @var list<array{user_name: string, action: string, subject: string, url: ?string, detail: ?string, created_at: string}> $rows */
        $rows = $this->db->all("SELECT user_name, action, subject, url, detail, created_at FROM audit_log{$sql} ORDER BY id", $bindings);

        foreach ($rows as $row) {
            fputcsv(
                $out,
                [
                    $row['created_at'],
                    self::cell($row['user_name']),
                    self::cell($row['action']),
                    self::cell($row['subject']),
                    self::cell($row['url'] ?? ''),
                    self::cell($row['detail'] ?? ''),
                ],
                separator: ';',
                enclosure: '"',
                escape: '',
            );
        }

        rewind($out);

        return (string) stream_get_contents($out);
    }

    /** JSON export of matching audit log entries, oldest first. */
    public function json(?int $userId = null, ?string $action = null, ?string $from = null, ?string $to = null): string
    {
        [$sql, $bindings] = $this->where($userId, $action, $from, $to);
        /** @var list<array{id: int|string, user_id: int|string|null, user_name: string, action: string, subject: string, url: ?string, detail: ?string, created_at: string}> $rows */
        $rows = $this->db->all("SELECT id, user_id, user_name, action, subject, url, detail, created_at FROM audit_log{$sql} ORDER BY id", $bindings);
        $items = [];

        foreach ($rows as $row) {
            $items[] = self::hydrate($row);
        }

        return (string) json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Deletes entries older than auditLogDays. @return int how many */
    public function prune(): int
    {
        $before = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - ($this->config->auditLogDays * 86_400));
        $count = (int) $this->db->value('SELECT COUNT(*) FROM audit_log WHERE created_at < ?', [$before]);
        $this->db->run('DELETE FROM audit_log WHERE created_at < ?', [$before]);

        return $count;
    }

    /**
     * Builds the WHERE clause and bindings for audit log queries.
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function where(?int $userId, ?string $action, ?string $from = null, ?string $to = null): array
    {
        $where = [];
        $bindings = [];

        if (null !== $userId) {
            $where[] = 'user_id = ?';
            $bindings[] = $userId;
        }

        $filter = match (true) {
            null === $action || '' === $action => null,
            // Everything people changed, without authentication events.
            'changes' === $action => ["action <> 'signed_in' AND NOT ({$this->db->like('action')})", ['auth.%']],
            // Sign-ins and security events, including legacy signed_in entries.
            'auth' === $action => ["(action = 'signed_in' OR action = 'auth' OR {$this->db->like('action')})", ['auth.%']],
            // 'page' matches page.created, page.updated, …
            default => ["(action = ? OR {$this->db->like('action')})", [$action, Db::escapeLike($action) . '.%']],
        };

        if (null !== $filter) {
            $where[] = $filter[0];
            array_push($bindings, ...$filter[1]);
        }

        if (null !== $from && '' !== $from) {
            $dateOnly = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $from);
            $where[] = 'created_at >= ?';
            $bindings[] = $dateOnly ? "{$from} 00:00:00" : $from;
        }

        if (null !== $to && '' !== $to) {
            $dateOnly = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $to);
            $where[] = 'created_at <= ?';
            $bindings[] = $dateOnly ? "{$to} 23:59:59" : $to;
        }

        return [[] === $where ? '' : ' WHERE ' . implode(' AND ', $where), $bindings];
    }

    /**
     * @param array{id: int|string, user_id: int|string|null, user_name: string, action: string, subject: string, url: ?string, detail: ?string, created_at: string} $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'user_id' => null === $row['user_id'] ? null : (int) $row['user_id'],
            'user' => $row['user_name'],
            'action' => $row['action'],
            'subject' => $row['subject'],
            'url' => $row['url'],
            'detail' => null === $row['detail'] ? null : json_decode($row['detail'], associative: true),
            'at' => $row['created_at'],
        ];
    }

    /** Neutralizes spreadsheet formula triggers (=, +, -, @, tab, CR) in a CSV cell. */
    private static function cell(string $value): string
    {
        $formula = 1 === preg_match('/^[=+\-@\t\r]/', $value);

        return $formula ? "'{$value}" : $value;
    }

    /** Whether the user has prior `auth.login` entries and none of them used this IP. */
    public function isNewSignInIp(int $userId, string $ip): bool
    {
        if ('' === $ip || 'unknown' === $ip) {
            return false;
        }

        /** @var list<array{detail: ?string}> $rows */
        $rows = $this->db->all("SELECT detail FROM audit_log WHERE user_id = ? AND action = 'auth.login'", [$userId]);

        if ([] === $rows) {
            return false;
        }

        $current = IpAddress::tryFrom($ip);

        foreach ($rows as $row) {
            if (null === $row['detail']) {
                continue;
            }

            /** @var mixed $detail */
            $detail = json_decode($row['detail'], associative: true);
            /** @var mixed $seen */
            $seen = is_array($detail) ? $detail['ip'] ?? null : null;

            if (! is_string($seen) || '' === $seen || 'unknown' === $seen) {
                continue;
            }

            $matches = $current instanceof IpAddress ? $current->equals($seen) : $seen === $ip;

            if ($matches) {
                return false;
            }
        }

        return true;
    }

    /** @return array{0: ?int, 1: string} */
    private function who(?int $userId): array
    {
        try {
            $user = $this->auth->user();
        } catch (Throwable) {
            $user = null; // the console has no session
        }

        if (null !== $user && (null === $userId || $userId === $user['id'])) {
            return [$user['id'], $user['name']];
        }

        if (null !== $userId) {
            /** @var array{name: string, email: string}|null $row */
            $row = $this->db->first('SELECT name, email FROM users WHERE id = ?', [$userId]);

            if (null === $row) {
                return [$userId, ''];
            }

            return [$userId, '' === $row['name'] ? $row['email'] : $row['name']];
        }

        return [null, PHP_SAPI === 'cli' ? 'console' : ''];
    }
}
