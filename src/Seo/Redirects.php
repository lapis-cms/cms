<?php

declare(strict_types=1);

namespace Lapis\Seo;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Support\SafeUrl;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;

use function dirname;
use function in_array;
use function mb_substr;
use function parse_url;
use function preg_match;
use function preg_replace;
use function random_int;
use function rawurldecode;
use function similar_text;
use function str_starts_with;
use function strlen;
use function Tempest\Intl\translate;
use function trim;

use const PHP_URL_PATH;

/**
 * 301/302 redirects and the 404 log. A page moved to a new path gets an
 * automatic 301 from its old path (chains are collapsed); the 404 log shows
 * what visitors looked for, with a suggested target.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods the redirects and 404 log tables, and the suggestions made from them.
final readonly class Redirects
{
    /** The 404 log keeps at most this many paths (the most recent ones). */
    private const int NOT_FOUND_LIMIT = 500;

    /** The database. */
    public function __construct(
        private Db $db,
    ) {}

    /** @return array{to: string, status: int}|null */
    public function find(string $path): ?array
    {
        /** @var array{to_url: string, status: int|string}|null $row */
        $row = $this->db->first('SELECT to_url, status FROM redirects WHERE from_path = ?', [self::path($path)]);

        if (null === $row) {
            return null;
        }

        $this->db->run('UPDATE redirects SET hits = hits + 1, last_hit_at = ? WHERE from_path = ?', [Db::now(), self::path($path)]);

        return ['to' => $row['to_url'], 'status' => (int) $row['status']];
    }

    /** @throws InvalidArgumentException a redirect that is not allowed (from the home page, to itself…) */
    public function add(string $from, string $to, int $status = 301, bool $auto = false): void
    {
        $from = self::path($from);
        // An unsafe address (javascript: and the like) counts as none.
        $to = SafeUrl::normalize($to) ?? '';

        if ('' === $from) {
            throw new InvalidArgumentException(translate('lapis.seo.home_page_cannot_redirected'));
        }

        if (! in_array($status, [301, 302], strict: true)) {
            throw new InvalidArgumentException(translate('lapis.seo.status_code_must_301_302'));
        }

        $invalid = '' === $to || ! str_starts_with($to, '/') && ! preg_match('#^https?://#i', $to);

        if ($invalid) {
            throw new InvalidArgumentException(translate('lapis.seo.target_must_path_https_address'));
        }

        if (str_starts_with($to, '/') && self::path($to) === $from) {
            throw new InvalidArgumentException(translate('lapis.seo.redirect_cannot_point_itself'));
        }

        $this->store($from, $to, $status, $auto);
    }

    /** Adds or replaces a redirect; collapses both forward and backward chains. */
    private function store(string $from, string $to, int $status, bool $auto): void
    {
        $from = mb_substr($from, start: 0, length: 255);

        $this->db->transaction(function () use ($from, $to, $status, $auto): void {
            // Collapse forward chain: if $to already redirects to $final, point straight to $final.
            /** @var ?string $next */
            $next = str_starts_with($to, '/') ? $this->db->value('SELECT to_url FROM redirects WHERE from_path = ?', [self::path($to)]) : null;
            $to = $next ?? $to;

            $this->db->upsert(
                'redirects',
                ['from_path' => $from, 'to_url' => $to, 'status' => $status, 'auto' => (int) $auto, 'created_at' => Db::now()],
                ['from_path'],
                ['to_url', 'status', 'auto'],
            );

            // No chains: everything that pointed to $from now points to $to.
            $this->db->run('UPDATE redirects SET to_url = ? WHERE to_url = ?', [$to, "/{$from}"]);
            // …and a redirect that now points to itself is gone.
            $this->db->run("DELETE FROM redirects WHERE to_url = {$this->db->concat("'/'", 'from_path')}");
            $this->db->run('DELETE FROM not_found WHERE path = ?', [$from]);
        });
    }

    /** A page moved: 301 from the old path, and the new path is no longer redirected anywhere. */
    public function pageMoved(string $old, string $new): void
    {
        $old = self::path($old);
        $new = self::path($new);

        if ($old === $new) {
            return;
        }

        $this->db->run('DELETE FROM redirects WHERE from_path = ?', [$new]);

        if ('' === $old) {
            return;
        }

        // Two different paths of the site, not the home page: nothing for add() to refuse.
        $this->store($old, "/{$new}", 301, auto: true);
    }

    /** Deletes a redirect. */
    public function delete(string $from): void
    {
        $this->db->run('DELETE FROM redirects WHERE from_path = ?', [self::path($from)]);
    }

    /** @return list<array{from: string, to: string, status: int, auto: bool, hits: int, last_hit_at: ?string}> */
    public function all(): array
    {
        /** @var list<array{from_path: string, to_url: string, status: int|string, auto: bool|int|string, hits: int|string, last_hit_at: ?string}> $rows */
        $rows = $this->db->all('SELECT from_path, to_url, status, auto, hits, last_hit_at FROM redirects ORDER BY created_at DESC, from_path');
        $all = [];

        foreach ($rows as $r) {
            $all[] = [
                'from' => "/{$r['from_path']}",
                'to' => $r['to_url'],
                'status' => (int) $r['status'],
                'auto' => ValueType::yes($r['auto']),
                'hits' => (int) $r['hits'],
                'last_hit_at' => $r['last_hit_at'],
            ];
        }

        return $all;
    }

    /** Logs a 404 for the SEO panel; bot probes for other software are not. */
    public function recordNotFound(string $path, ?string $referrer): void
    {
        $path = self::path($path);

        // Bots probing for other software are not worth listing.
        $matched = 1 === preg_match('#(^|/)(wp-|xmlrpc|\.env|\.git|phpmyadmin|cgi-bin)|\.(php|asp|aspx|jsp|sql|bak|zip)$#i', $path);

        if ($matched) {
            return;
        }

        $now = Db::now();
        $this->db->upsert(
            'not_found',
            [
                // VARCHAR(255) on MySQL and PostgreSQL: keep within column length.
                'path' => mb_substr($path, start: 0, length: 255),
                'hits' => 1,
                'referrer' => null === $referrer ? null : mb_substr($referrer, start: 0, length: 500),
                'first_at' => $now,
                'last_at' => $now,
            ],
            ['path'],
            ['hits' => 'not_found.hits + 1', 'last_at', 'referrer' => 'COALESCE(:new.referrer, not_found.referrer)'],
        );

        $prune = random_int(1, max: 50) === 1;

        if ($prune) {
            // The inner select in a derived table: MySQL takes no LIMIT in an IN subquery.
            $this->db->run(
                "DELETE FROM not_found WHERE path NOT IN (SELECT path FROM (SELECT path FROM not_found ORDER BY last_at DESC{$this->db->limit(self::NOT_FOUND_LIMIT)}) AS kept)",
            );
        }
    }

    /** @return list<array{path: string, hits: int, referrer: ?string, last_at: string}> most requested first */
    public function notFound(int $limit = 50): array
    {
        /** @var list<array{path: string, hits: int|string, referrer: ?string, last_at: string}> $rows */
        $rows = $this->db->all("SELECT path, hits, referrer, last_at FROM not_found ORDER BY hits DESC, last_at DESC{$this->db->limit($limit)}");
        $list = [];

        foreach ($rows as $r) {
            $list[] = ['path' => "/{$r['path']}", 'hits' => (int) $r['hits'], 'referrer' => $r['referrer'], 'last_at' => $r['last_at']];
        }

        return $list;
    }

    /** Drops a path from the 404 log. */
    public function dismissNotFound(string $path): void
    {
        $this->db->run('DELETE FROM not_found WHERE path = ?', [self::path($path)]);
    }

    /**
     * The most similar existing path, e.g. /contactt → /contact,
     * /blog/old-title → /blog/new-title (same folder, similar last segment).
     *
     * @param list<string> $candidates paths without leading slash
     */
    public static function suggest(string $path, array $candidates): ?string
    {
        $path = self::path($path);
        $best = null;
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            // similar_text()'s percentage, without its by-reference argument.
            $length = strlen($path) + strlen($candidate);
            $percent = 0 === $length ? 0.0 : (similar_text($path, $candidate) * 200) / $length;
            $score = $percent + (dirname($path) === dirname($candidate) ? 15 : 0);

            if ($score > $bestScore) {
                $best = $candidate;
                $bestScore = $score;
            }
        }

        return null !== $best && $bestScore >= 55 ? "/{$best}" : null;
    }

    /**
     * A path as redirects store it: decoded, without query, repeated or outer slashes.
     *
     * @pure
     */
    public static function path(string $path): string
    {
        $path = (string) parse_url(rawurldecode(trim($path)), PHP_URL_PATH);

        return trim(preg_replace('#/+#', replacement: '/', subject: $path) ?? '', characters: '/');
    }
}
