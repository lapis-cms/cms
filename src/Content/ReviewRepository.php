<?php

declare(strict_types=1);

namespace Lapis\Content;

use InvalidArgumentException;
use Lapis\Auth\User;
use Lapis\Database\Db;
use Lapis\Events\ReviewApproved;
use Lapis\Events\ReviewRejected;
use Lapis\Events\ReviewSubmitted;
use Lapis\Mail\ReviewSubmittedMail;
use Tempest\Container\Singleton;

use function array_fill;
use function array_filter;
use function array_key_exists;
use function array_unique;
use function array_values;
use function count;
use function implode;
use function mb_substr;
use function str_starts_with;
use function substr;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

/**
 * Editorial approval workflow: stores review requests, lets editors submit
 * draft scopes for review, and lets admins approve (publishing drafts) or
 * request changes (keeping drafts intact with feedback).
 *
 * @phpstan-type ReviewRow array{
 *     id: int|string,
 *     scope: string,
 *     page_id: int|string|null,
 *     status: string,
 *     submitted_by: int|string,
 *     submitted_note: ?string,
 *     reviewed_by: int|string|null,
 *     review_note: ?string,
 *     created_at: string,
 *     reviewed_at: ?string,
 * }
 * @phpstan-type ReviewItem array{
 *     id: int,
 *     scope: string,
 *     page_id: ?int,
 *     status: string,
 *     submitted_by: int,
 *     author_name: string,
 *     submitted_note: ?string,
 *     reviewed_by: ?int,
 *     reviewer_name: ?string,
 *     review_note: ?string,
 *     created_at: string,
 *     reviewed_at: ?string,
 *     page: ?array{title: string, path: string, url: ?string},
 *     published?: int,
 * }
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods review lifecycle and row hydration with user/page lookups.
final readonly class ReviewRepository
{
    /** Review is waiting for an admin's decision. */
    public const string STATUS_PENDING = 'pending';

    /** Review was approved and its drafts were published. */
    public const string STATUS_APPROVED = 'approved';

    /** Admin requested changes; drafts remain unpublished. */
    public const string STATUS_REJECTED = 'rejected';

    /** The database, block/page repositories, and optional admin mail notifier. */
    public function __construct(
        private Db $db,
        private BlockRepository $blocks,
        private PageRepository $pages,
        private ReviewSubmittedMail $mail,
    ) {}

    /**
     * Creates or updates a pending review request for the given scope.
     *
     * @return ReviewItem
     *
     * @throws InvalidArgumentException never: the row was just written
     */
    public function submit(string $scope, ?int $pageId, User $author, string $note = ''): array
    {
        $resolvedPageId = $pageId ?? self::pageIdFromScope($scope);
        $authorId = (int) $author->id->value;
        $cleanNote = mb_substr(trim($note), start: 0, length: 1000);
        $storedNote = '' === $cleanNote ? null : $cleanNote;
        $id = $this->upsertPending($scope, $resolvedPageId, $authorId, $storedNote);

        event(new ReviewSubmitted($id, $scope, $resolvedPageId, $authorId, $cleanNote));

        $item = $this->requireItem($id);
        $pageTitle = $item['page']['title'] ?? $scope;
        $pageUrl = $item['page']['url'] ?? null;
        $this->mail->notifyAdmins($author->displayName(), $pageTitle, $pageUrl, $cleanNote, $authorId);

        return $item;
    }

    /**
     * Approves a pending review request and publishes its scope's drafts.
     *
     * @return ReviewItem
     *
     * @throws InvalidArgumentException when the review request does not exist or is no longer pending
     */
    public function approve(int $id, User $admin, string $note = ''): array
    {
        $row = $this->rawRow($id);

        if (null === $row) {
            throw new InvalidArgumentException(translate('lapis.http.review_not_found'));
        }

        if (self::STATUS_PENDING !== $row['status']) {
            throw new InvalidArgumentException(translate('lapis.http.review_not_pending'));
        }

        $adminId = (int) $admin->id->value;
        $cleanNote = mb_substr(trim($note), start: 0, length: 1000);
        $storedNote = '' === $cleanNote ? null : $cleanNote;
        $published = $this->blocks->publish([$row['scope']], userId: $adminId);

        $this->db->run(
            'UPDATE review_requests SET status = ?, reviewed_by = ?, review_note = ?, reviewed_at = ? WHERE id = ?',
            [self::STATUS_APPROVED, $adminId, $storedNote, Db::now(), $id],
        );

        $pageId = null === $row['page_id'] ? null : (int) $row['page_id'];
        event(new ReviewApproved($id, $row['scope'], $pageId, $adminId, $cleanNote, $published));

        $item = $this->requireItem($id);
        $item['published'] = $published;

        return $item;
    }

    /**
     * Requests changes on a pending review request; drafts remain unpublished.
     *
     * @return ReviewItem
     *
     * @throws InvalidArgumentException when the review request does not exist or is no longer pending
     */
    public function reject(int $id, User $admin, string $note = ''): array
    {
        $row = $this->rawRow($id);

        if (null === $row) {
            throw new InvalidArgumentException(translate('lapis.http.review_not_found'));
        }

        if (self::STATUS_PENDING !== $row['status']) {
            throw new InvalidArgumentException(translate('lapis.http.review_not_pending'));
        }

        $adminId = (int) $admin->id->value;
        $cleanNote = mb_substr(trim($note), start: 0, length: 1000);
        $storedNote = '' === $cleanNote ? null : $cleanNote;

        $this->db->run(
            'UPDATE review_requests SET status = ?, reviewed_by = ?, review_note = ?, reviewed_at = ? WHERE id = ?',
            [self::STATUS_REJECTED, $adminId, $storedNote, Db::now(), $id],
        );

        $pageId = null === $row['page_id'] ? null : (int) $row['page_id'];
        event(new ReviewRejected($id, $row['scope'], $pageId, $adminId, $cleanNote));

        return $this->requireItem($id);
    }

    /**
     * Lists all pending review requests with author name, page title/path, note and timestamp.
     *
     * @return list<ReviewItem>
     */
    public function pending(): array
    {
        /** @var list<ReviewRow> $rows */
        $rows = $this->db->all('SELECT * FROM review_requests WHERE status = ? ORDER BY created_at DESC, id DESC', [self::STATUS_PENDING]);

        return $this->hydrateAll($rows);
    }

    /**
     * Recent rejected review requests for a user (latest feedback per scope that does not have a newer pending/approved request).
     *
     * @return list<ReviewItem>
     */
    public function recentRejectedFor(int $userId, int $limit = 10): array
    {
        $limitSql = $this->db->limit($limit, 0);
        /** @var list<ReviewRow> $rows */
        $rows = $this->db->all(
            "SELECT * FROM review_requests WHERE submitted_by = ? AND status = ? ORDER BY reviewed_at DESC, id DESC{$limitSql}",
            [$userId, self::STATUS_REJECTED],
        );

        if ([] === $rows) {
            return [];
        }

        // Only show scopes whose latest request is still this rejected one.
        $filtered = [];
        $seen = [];

        foreach ($rows as $row) {
            $scope = $row['scope'];

            if (array_key_exists($scope, $seen)) {
                continue;
            }

            $seen[$scope] = true;
            /** @var array{id: int|string, status: string}|null $latest */
            $latest = $this->db->first('SELECT id, status FROM review_requests WHERE scope = ? ORDER BY id DESC', [$scope]);

            if (null !== $latest && (int) $latest['id'] === (int) $row['id']) {
                $filtered[] = $row;
            }
        }

        return $this->hydrateAll($filtered);
    }

    /** Number of pending review requests. */
    public function pendingCount(): int
    {
        return (int) $this->db->value('SELECT COUNT(*) FROM review_requests WHERE status = ?', [self::STATUS_PENDING]);
    }

    /**
     * Finds a single review request by id.
     *
     * @return ?ReviewItem
     */
    public function find(int $id): ?array
    {
        $row = $this->rawRow($id);

        return null === $row ? null : $this->hydrateAll([$row])[0] ?? null;
    }

    /** Updates an existing pending request for $scope or inserts a new one, returning its id. */
    private function upsertPending(string $scope, ?int $pageId, int $authorId, ?string $storedNote): int
    {
        $now = Db::now();
        /** @var array{id: int|string}|null $existing */
        $existing = $this->db->first('SELECT id FROM review_requests WHERE scope = ? AND status = ? ORDER BY id DESC', [$scope, self::STATUS_PENDING]);

        if (null !== $existing) {
            $id = (int) $existing['id'];
            $this->db->run(
                'UPDATE review_requests SET page_id = ?, submitted_by = ?, submitted_note = ?, created_at = ? WHERE id = ?',
                [$pageId, $authorId, $storedNote, $now, $id],
            );

            return $id;
        }

        return $this->db->insert('review_requests', [
            'scope' => $scope,
            'page_id' => $pageId,
            'status' => self::STATUS_PENDING,
            'submitted_by' => $authorId,
            'submitted_note' => $storedNote,
            'reviewed_by' => null,
            'review_note' => null,
            'created_at' => $now,
            'reviewed_at' => null,
        ]);
    }

    /** @return ?ReviewRow */
    private function rawRow(int $id): ?array
    {
        /** @var ?ReviewRow */
        return $this->db->first('SELECT * FROM review_requests WHERE id = ?', [$id]);
    }

    /**
     * @return ReviewItem
     *
     * @throws InvalidArgumentException when the review request does not exist
     */
    private function requireItem(int $id): array
    {
        $item = $this->find($id);

        if (null === $item) {
            throw new InvalidArgumentException(translate('lapis.http.review_not_found'));
        }

        return $item;
    }

    /**
     * Hydrates raw rows with author/reviewer names and page metadata.
     *
     * @param list<ReviewRow> $rows
     * @return list<ReviewItem>
     */
    private function hydrateAll(array $rows): array
    {
        if ([] === $rows) {
            return [];
        }

        $userIds = [];
        $pageIds = [];

        foreach ($rows as $row) {
            $userIds[] = (int) $row['submitted_by'];

            if (null !== $row['reviewed_by']) {
                $userIds[] = (int) $row['reviewed_by'];
            }

            $pid = self::resolvePageId($row);

            if (null !== $pid) {
                $pageIds[] = $pid;
            }
        }

        $users = $this->userNames(array_values(array_unique($userIds)));
        $pages = $this->pageInfo(array_values(array_unique(array_filter($pageIds))));
        $items = [];

        foreach ($rows as $row) {
            $items[] = self::hydrateRow($row, $users, $pages);
        }

        return $items;
    }

    /**
     * Hydrates one raw row using pre-fetched user names and page metadata.
     *
     * @param ReviewRow $row
     * @param array<int, string> $users
     * @param array<int, array{title: string, path: string, url: string}> $pages
     * @return ReviewItem
     */
    private static function hydrateRow(array $row, array $users, array $pages): array
    {
        $submittedBy = (int) $row['submitted_by'];
        $reviewedBy = null === $row['reviewed_by'] ? null : (int) $row['reviewed_by'];
        $pageId = null === $row['page_id'] ? null : (int) $row['page_id'];

        return [
            'id' => (int) $row['id'],
            'scope' => $row['scope'],
            'page_id' => $pageId,
            'status' => $row['status'],
            'submitted_by' => $submittedBy,
            'author_name' => $users[$submittedBy] ?? '',
            'submitted_note' => $row['submitted_note'],
            'reviewed_by' => $reviewedBy,
            'reviewer_name' => null === $reviewedBy ? null : $users[$reviewedBy] ?? null,
            'review_note' => $row['review_note'],
            'created_at' => $row['created_at'],
            'reviewed_at' => $row['reviewed_at'],
            'page' => self::pageMeta($row, $pages),
        ];
    }

    /**
     * Page title/path/url for a review row, or global metadata for global scopes.
     *
     * @param ReviewRow $row
     * @param array<int, array{title: string, path: string, url: string}> $pages
     * @return ?array{title: string, path: string, url: ?string}
     */
    private static function pageMeta(array $row, array $pages): ?array
    {
        $isGlobal = BlockRepository::GLOBAL === $row['scope'] || str_starts_with($row['scope'], 'global:');

        if ($isGlobal) {
            return ['title' => translate('lapis.http.global'), 'path' => '', 'url' => null];
        }

        $resolvedPageId = self::resolvePageId($row);

        return null === $resolvedPageId ? null : $pages[$resolvedPageId] ?? null;
    }

    /**
     * Resolves a page id from a review row's page_id column or its scope string.
     *
     * @param ReviewRow $row
     */
    private static function resolvePageId(array $row): ?int
    {
        if (null !== $row['page_id']) {
            return (int) $row['page_id'];
        }

        return self::pageIdFromScope($row['scope']);
    }

    /** Extracts a page id from a `page:<id>` scope, or null. */
    private static function pageIdFromScope(string $scope): ?int
    {
        return str_starts_with($scope, 'page:') ? (int) substr($scope, offset: 5) : null;
    }

    /**
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function userNames(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $placeholders = implode(', ', array_fill(start_index: 0, count: count($ids), value: '?'));
        /** @var list<array{id: int|string, name: string, email: string}> $rows */
        $rows = $this->db->all("SELECT id, name, email FROM users WHERE id IN ({$placeholders})", $ids);
        $map = [];

        foreach ($rows as $row) {
            $map[(int) $row['id']] = '' === $row['name'] ? $row['email'] : $row['name'];
        }

        return $map;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array{title: string, path: string, url: string}>
     */
    private function pageInfo(array $ids): array
    {
        $map = [];

        foreach ($ids as $id) {
            $page = $this->pages->find($id);

            if (null !== $page) {
                $map[$id] = ['title' => $page->title, 'path' => $page->path, 'url' => $page->url()];
            }
        }

        return $map;
    }
}
