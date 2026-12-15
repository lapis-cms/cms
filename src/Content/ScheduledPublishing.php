<?php

declare(strict_types=1);

namespace Lapis\Content;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\PageTrashed;
use Lapis\Paths;
use Tempest\Container\Singleton;
use Tempest\EventBus\EventHandler;

use function file_get_contents;
use function file_put_contents;
use function is_file;
use function Tempest\Clock\now;
use function trim;

use const LOCK_EX;

/**
 * "Publish this page's drafts at 8:00 tomorrow." Due schedules run from the
 * scheduler (publish:scheduled, every minute) and, for hosts without cron,
 * at the start of the next page request: the time of the next one is kept in
 * a small file, so a request costs one file read.
 */
#[Singleton]
// @mago-expect lint:too-many-methods the schedules table: publish and expiry times of the same rows.
final readonly class ScheduledPublishing
{
    /** The schedules' table, the blocks it publishes, and the cache folder where the next time is kept. */
    public function __construct(
        private Db $db,
        private BlockRepository $blocks,
        private PageRepository $pages,
        private Paths $paths,
    ) {}

    /** Publishes a scope's drafts at a unix time (replacing an earlier schedule of it). */
    public function schedule(string $scope, int $at, ?int $userId): void
    {
        $this->db->upsert('schedules', ['scope' => $scope, 'publish_at' => $at, 'created_by' => $userId, 'created_at' => Db::now()], ['scope'], ['publish_at', 'created_by']);
        $this->rememberNext();
    }

    /**
     * Unpublishes a stored page (back to a draft) at a unix time, or never with null.
     *
     * @throws InvalidArgumentException never: the page is stored
     */
    public function scheduleUnpublish(Page $page, ?int $at): Page
    {
        $page = $this->pages->update($page, ['unpublish_at' => $at]);
        $this->rememberNext();

        return $page;
    }

    /** Drops a scope's schedule. */
    public function cancel(string $scope): void
    {
        $this->db->run('DELETE FROM schedules WHERE scope = ?', [$scope]);
        $this->rememberNext();
    }

    /** Cancels any scheduled publish or expiry when its page moves to the trash. */
    #[EventHandler]
    public function onPageTrashed(PageTrashed $event): void
    {
        $this->cancel($event->page->scope());
    }

    /** Rebuilds the cached timestamp of the next scheduled publish. */
    public function refresh(): void
    {
        $this->rememberNext();
    }

    /**
     * Every schedule.
     *
     * @return array<string, int> scope => unix time
     */
    public function all(): array
    {
        /** @var list<array{scope: string, publish_at: int|string}> $rows */
        $rows = $this->db->all('SELECT scope, publish_at FROM schedules');
        $all = [];

        foreach ($rows as $row) {
            $all[$row['scope']] = (int) $row['publish_at'];
        }

        return $all;
    }

    /** Cheap check for page requests. */
    public function runIfDue(): int
    {
        $file = $this->file();
        $remembered = is_file($file);

        if (! $remembered) {
            $this->rememberNext();
            $remembered = is_file($file);
        }

        $next = $remembered ? trim((string) file_get_contents($file)) : '';
        $due = '' !== $next && (int) $next <= now()->getTimestamp()->getSeconds();

        return $due ? $this->runDue() : 0;
    }

    /**
     * Publishes every schedule that is due and hides expired pages; the number of drafts published.
     */
    public function runDue(): int
    {
        $published = 0;
        $now = now()->getTimestamp()->getSeconds();
        /** @var list<array{scope: string, created_by: int|string|null}> $due */
        $due = $this->db->all('SELECT scope, created_by FROM schedules WHERE publish_at <= ?', [$now]);

        foreach ($due as $row) {
            // Delete only if still due: a concurrent reschedule to the future must stay intact.
            $this->db->run('DELETE FROM schedules WHERE scope = ? AND publish_at <= ?', [$row['scope'], $now]);
            $published += $this->blocks->publish([$row['scope']], null === $row['created_by'] ? null : (int) $row['created_by']);
        }

        $this->unpublishDue($now);
        $this->rememberNext();

        return $published;
    }

    /**
     * Hides the published pages whose expiry has come; a page already hidden or deleted just loses its mark.
     */
    private function unpublishDue(int $now): void
    {
        /** @var list<array{id: int|string}> $due */
        $due = $this->db->all('SELECT id FROM pages WHERE unpublish_at IS NOT NULL AND deleted_at IS NULL AND unpublish_at <= ?', [$now]);

        foreach ($due as $row) {
            $page = $this->pages->find((int) $row['id']);
            $changes = ['unpublish_at' => null];

            if (null !== $page && $page->isPublished()) {
                $changes['status'] = 'draft';
            }

            if (null === $page) {
                continue;
            }

            // @mago-expect lint:no-empty-catch-clause a stored page cannot fail to update; skip it rather than stop the other schedules.
            try {
                $this->pages->update($page, $changes);
            } catch (InvalidArgumentException) {
            }
        }
    }

    /** Writes the next time a schedule is due, so page requests can check it without the database. */
    private function rememberNext(): void
    {
        /** @var int|string|null $next */
        $next = $this->db->value('SELECT MIN(at) FROM (SELECT publish_at AS at FROM schedules UNION ALL SELECT unpublish_at FROM pages WHERE deleted_at IS NULL) due');
        file_put_contents($this->file(), null === $next ? '' : (string) $next, LOCK_EX);
    }

    /** Where the next time is kept. */
    private function file(): string
    {
        return $this->paths->cache('next-scheduled-publish');
    }
}
