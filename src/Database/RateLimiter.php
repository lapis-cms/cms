<?php

declare(strict_types=1);

namespace Lapis\Database;

use Tempest\Container\Singleton;

use function intdiv;
use function max;
use function random_int;
use function Tempest\Clock\now;

/**
 * @internal Fixed-window counter in `rate_limits` shared by RateLimit middleware and form SpamGuard.
 */
#[Singleton]
final readonly class RateLimiter
{
    /** The database storing counters across workers. */
    public function __construct(
        private Db $db,
    ) {}

    /**
     * Increments the counter for $key inside the current $windowSeconds bucket and returns hits + Retry-After seconds.
     *
     * @return array{hits: int, retryAfter: int}
     */
    public function hit(string $key, int $windowSeconds): array
    {
        $now = now()->getTimestamp()->getSeconds();
        $start = intdiv($now, $windowSeconds) * $windowSeconds;

        $this->db->upsert(
            'rate_limits',
            ['key' => $key, 'window_start' => $start, 'expires_at' => $start + $windowSeconds, 'hits' => 1],
            ['key'],
            // hits first: on MySQL each assignment sees the ones before it.
            ['hits' => 'CASE WHEN :old.window_start = :new.window_start THEN :old.hits + 1 ELSE 1 END', 'window_start', 'expires_at'],
        );

        $hits = (int) $this->db->value('SELECT hits FROM rate_limits WHERE "key" = ?', [$key]);

        // Occasionally forget finished windows.
        $tidy = random_int(1, max: 200) === 1;

        if ($tidy) {
            $this->db->run('DELETE FROM rate_limits WHERE expires_at < ?', [$now]);
        }

        return ['hits' => $hits, 'retryAfter' => max(1, $start + $windowSeconds - $now)];
    }
}
