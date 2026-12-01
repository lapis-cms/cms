<?php

declare(strict_types=1);

namespace Lapis\Audit;

use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Tempest\Container\Singleton;
use Throwable;

use function array_push;
use function gmdate;
use function implode;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function Tempest\Clock\now;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_SAPI;

/**
 * Who did what and when: publishing, pages, settings, media, data, users,
 * sign-ins. Filled from Lapis events (AuditLogger); read in the editor's Log
 * panel (admins). Kept for auditLogDays (lapis.config.php).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity the log's four operations: record, list with its filters, prune, and whose entry it is.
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
        [$userId, $userName] = $this->who($userId);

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
        $where = [];
        $bindings = [];

        if (null !== $userId) {
            $where[] = 'user_id = ?';
            $bindings[] = $userId;
        }

        $filter = match (true) {
            null === $action || '' === $action => null,
            // Everything people changed, without the sign-ins.
            'changes' === $action => ["action <> 'signed_in'", []],
            // 'page' matches page.created, page.updated, …
            default => ["(action = ? OR {$this->db->like('action')})", [$action, Db::escapeLike($action) . '.%']],
        };

        if (null !== $filter) {
            $where[] = $filter[0];
            array_push($bindings, ...$filter[1]);
        }

        $sql = [] === $where ? '' : ' WHERE ' . implode(' AND ', $where);
        /** @var list<array{id: int|string, user_id: int|string|null, user_name: string, action: string, subject: string, url: ?string, detail: ?string, created_at: string}> $rows */
        $rows = $this->db->all(
            "SELECT id, user_id, user_name, action, subject, url, detail, created_at FROM audit_log{$sql} ORDER BY id DESC"
                . $this->db->limit(max(1, min($limit, 200)), max(0, $offset)),
            $bindings,
        );
        $items = [];

        foreach ($rows as $row) {
            $items[] = [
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

        return [
            'items' => $items,
            'total' => (int) $this->db->value("SELECT COUNT(*) FROM audit_log{$sql}", $bindings),
        ];
    }

    /** Deletes entries older than auditLogDays. @return int how many */
    public function prune(): int
    {
        $before = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - ($this->config->auditLogDays * 86_400));
        $count = (int) $this->db->value('SELECT COUNT(*) FROM audit_log WHERE created_at < ?', [$before]);
        $this->db->run('DELETE FROM audit_log WHERE created_at < ?', [$before]);

        return $count;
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
