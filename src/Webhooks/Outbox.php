<?php

declare(strict_types=1);

namespace Lapis\Webhooks;

use Lapis\Assets\HttpFetcher;
use Lapis\Assets\HttpResult;
use Lapis\Database\Db;
use SensitiveParameter;
use Throwable;

use function count;
use function gmdate;
use function hash_hmac;
use function is_array;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function Tempest\Clock\now;
use function Tempest\defer;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const PHP_SAPI;

/**
 * Outgoing webhooks that are not lost: each delivery is a row of lapis_outbox,
 * POSTed with X-Lapis-Event, X-Lapis-Delivery (the row's id, for the receiver
 * to drop duplicates) and, with a secret, X-Lapis-Signature. A failure waits
 * (BACKOFF) and is tried again by process() (webhooks:process, every minute)
 * until max_attempts, then it is marked failed (webhooks:retry).
 *
 * @phpstan-type OutboxRow array{id: int, event: string, url: string, payload: string, secret: ?string, attempts: int, max_attempts: int}
 * @phpstan-type Delivery array{id: int, event: string, url: string, status: string, attempts: int, max_attempts: int, next_attempt_at: ?string, last_status: ?int, last_error: ?string, delivered_at: ?string, created_at: string}
 */
// @mago-expect lint:cyclomatic-complexity queueing, sending, retrying and the log of one table, kept together.
final readonly class Outbox
{
    /** Tries before a delivery is marked failed. */
    public const int MAX_ATTEMPTS = 5;

    /** Seconds before the next try after the 1st, 2nd… failure; the last one repeats. */
    public const array BACKOFF = [60, 300, 1800, 7200];

    /** The JSON the receiver gets: how TempestHttpFetcher::postJson() encodes it, so the signature matches the body byte for byte. */
    private const int JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** The log's columns: everything but the payload and the secret. */
    private const string COLUMNS = 'id, event, url, status, attempts, max_attempts, next_attempt_at, last_status, last_error, delivered_at, created_at';

    /** The database and the HTTP client (a test's FakeHttpFetcher). */
    public function __construct(
        private Db $db,
        private HttpFetcher $http,
    ) {}

    /**
     * Queues a delivery for the next process(); its id.
     *
     * @param array<array-key, mixed> $payload
     */
    public function enqueue(string $event, string $url, array $payload, #[SensitiveParameter] ?string $secret = null, int $maxAttempts = self::MAX_ATTEMPTS): int
    {
        return $this->db->insert('lapis_outbox', [
            'event' => $event,
            'url' => $url,
            'payload' => (string) json_encode($payload, self::JSON | JSON_INVALID_UTF8_SUBSTITUTE),
            'secret' => '' === $secret ? null : $secret,
            'status' => 'pending',
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'created_at' => Db::now(),
        ]);
    }

    /**
     * Queues a delivery and tries it at once: after the response on the web,
     * right away in the console and tests. A failure stays queued for process().
     *
     * @param array<array-key, mixed> $payload
     */
    public function send(string $event, string $url, array $payload, #[SensitiveParameter] ?string $secret = null, int $maxAttempts = self::MAX_ATTEMPTS): int
    {
        $id = $this->enqueue($event, $url, $payload, $secret, $maxAttempts);
        $attempt = fn (): ?string => $this->attempt($id);

        // shortcut: process() may pick the row up while the deferred try runs (a rare double delivery). Receivers drop duplicates by X-Lapis-Delivery; add a claim column if that is not enough.
        if (PHP_SAPI === 'cli') {
            $attempt();

            return $id;
        }

        defer($attempt);

        return $id;
    }

    /**
     * Sends the pending deliveries that are due, oldest first.
     *
     * @return array{delivered: int, retried: int, failed: int}
     */
    public function process(int $limit = 50): array
    {
        $counts = ['delivered' => 0, 'retried' => 0, 'failed' => 0];
        $page = $this->db->limit(max(1, $limit));
        /** @var list<OutboxRow> $due */
        $due = $this->db->all("SELECT * FROM lapis_outbox WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= ?) ORDER BY id{$page}", [Db::now()]);

        foreach ($due as $row) {
            $counts[$this->deliver($row)]++;
        }

        return $counts;
    }

    /** Sends one pending delivery now (due or not); its outcome, null when there is no such pending delivery. */
    public function attempt(int $id): ?string
    {
        /** @var OutboxRow|null $row */
        $row = $this->db->first("SELECT * FROM lapis_outbox WHERE id = ? AND status = 'pending'", [$id]);

        return null === $row ? null : $this->deliver($row);
    }

    /** Queues a failed delivery (or every failed one) again with fresh attempts; how many. */
    public function retry(?int $id = null): int
    {
        $where = "status = 'failed'" . (null === $id ? '' : ' AND id = ?');
        $bindings = null === $id ? [] : [$id];
        $count = (int) $this->db->value("SELECT COUNT(*) FROM lapis_outbox WHERE {$where}", $bindings);
        $this->db->update('lapis_outbox', ['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null], $where, $bindings);

        return $count;
    }

    /** Deletes delivered and failed deliveries older than the days; how many. */
    public function prune(int $days): int
    {
        $before = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - ($days * 86_400));
        $where = "status IN ('delivered', 'failed') AND created_at < ?";
        $count = (int) $this->db->value("SELECT COUNT(*) FROM lapis_outbox WHERE {$where}", [$before]);
        $this->db->run("DELETE FROM lapis_outbox WHERE {$where}", [$before]);

        return $count;
    }

    /**
     * The delivery log, newest first; never the secret (nor the payload).
     *
     * @return list<Delivery>
     */
    public function log(?string $status = null, int $limit = 100): array
    {
        $where = null === $status ? '' : ' WHERE status = ?';

        /** @var list<Delivery> */
        return $this->db->all('SELECT ' . self::COLUMNS . " FROM lapis_outbox{$where} ORDER BY id DESC" . $this->db->limit($limit), null === $status ? [] : [$status]);
    }

    /**
     * One delivery of the log, or null.
     *
     * @return Delivery|null
     */
    public function find(int $id): ?array
    {
        /** @var Delivery|null */
        return $this->db->first('SELECT ' . self::COLUMNS . ' FROM lapis_outbox WHERE id = ?', [$id]);
    }

    /**
     * POSTs the row and records the outcome.
     *
     * @param OutboxRow $row
     * @return 'delivered'|'retried'|'failed'
     */
    private function deliver(array $row): string
    {
        $id = $row['id'];
        /** @var mixed $decoded */
        $decoded = json_decode($row['payload'], associative: true);
        $payload = is_array($decoded) ? $decoded : [];
        $headers = ['X-Lapis-Event' => $row['event'], 'X-Lapis-Delivery' => (string) $id];
        $secret = (string) $row['secret'];

        if ('' !== $secret) {
            $headers['X-Lapis-Signature'] = 'sha256=' . hash_hmac('sha256', (string) json_encode($payload, self::JSON), $secret);
        }

        try {
            $result = $this->http->postJson($row['url'], $payload, $headers);
            $error = 0 === $result->status ? 'No answer (network error or timeout)' : "HTTP {$result->status}: " . mb_substr($result->body, start: 0, length: 500);
        } catch (Throwable $exception) {
            $result = new HttpResult(0);
            $error = mb_substr($exception->getMessage(), start: 0, length: 500);
        }

        $attempts = $row['attempts'] + 1;
        $status = match (true) {
            $result->ok() => 'delivered',
            $attempts >= $row['max_attempts'] => 'failed',
            default => 'pending',
        };
        $wait = self::BACKOFF[max(0, min($attempts, count(self::BACKOFF)) - 1)] ?? 0;

        $this->db->update(
            'lapis_outbox',
            [
                'status' => $status,
                'attempts' => $attempts,
                'last_status' => 0 === $result->status ? null : $result->status,
                'last_error' => $result->ok() ? null : $error,
                'delivered_at' => $result->ok() ? Db::now() : null,
                'next_attempt_at' => 'pending' === $status ? gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() + $wait) : null,
            ],
            'id = ?',
            [$id],
        );

        return 'pending' === $status ? 'retried' : $status;
    }
}
