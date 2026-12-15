<?php

declare(strict_types=1);

namespace Lapis\Content;

use Lapis\Database\Db;
use Lapis\Events\BlockSaved;
use Lapis\Events\BlocksPublished;
use Lapis\Events\DraftsDiscarded;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;
use Tempest\Database\Config\DatabaseDialect;

use function array_column;
use function array_fill;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function explode;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function min;
use function strlen;
use function substr;
use function Tempest\EventBus\event;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Stores editable blocks. Every block has a published `value` and an optional
 * `draft`. Editors see drafts, visitors see published values; publishing
 * copies drafts over and records a revision.
 *
 * @phpstan-type BlockRow array{scope: string, name: string, type: string, value: ?string, draft: ?string, has_draft: bool|int|string, version: int|string}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the blocks table: drafts, publishing, revisions and the per-request cache work on the same rows.
final class BlockRepository
{
    /** The scope of the blocks every page shares. */
    public const string GLOBAL = 'global';

    /** @var array<string, array<string, BlockRow>> scope => name => row */
    private array $loaded = [];

    /** The database. */
    public function __construct(
        private readonly Db $db,
    ) {}

    /** @return array<string, BlockRow> */
    private function scope(string $scope): array
    {
        if (! array_key_exists($scope, $this->loaded)) {
            /** @var list<BlockRow> $rows */
            $rows = $this->db->all('SELECT scope, name, type, value, draft, has_draft, version FROM blocks WHERE scope = ?', [$scope]);
            $byName = [];

            foreach ($rows as $row) {
                $byName[$row['name']] = $row;
            }

            $this->loaded[$scope] = $byName;
        }

        return $this->loaded[$scope];
    }

    // @mago-expect lint:no-boolean-flag-parameter the draft or the published value, called with draft: true.
    /** A block's value: the draft or the published one, null for none. */
    public function value(string $scope, string $name, bool $draft = false): mixed
    {
        $row = $this->scope($scope)[$name] ?? null;

        if (null === $row) {
            return null;
        }

        $raw = $draft && ValueType::yes($row['has_draft']) ? $row['draft'] : $row['value'];

        return null === $raw ? null : json_decode($raw, associative: true);
    }

    /** Whether a block has an unpublished draft. */
    public function hasDraft(string $scope, string $name): bool
    {
        return ValueType::yes($this->scope($scope)[$name]['has_draft'] ?? false);
    }

    /** A block's version: how many times its draft was saved or discarded (0 for a block never saved). */
    public function version(string $scope, string $name): int
    {
        return (int) ($this->scope($scope)[$name]['version'] ?? 0);
    }

    /**
     * Saves a block's draft; one equal to the published value is no draft.
     *
     * @return int the block's new version
     */
    public function saveDraft(string $scope, string $name, string $type, mixed $value, ?int $userId = null): int
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = 0;

        $this->db->transaction(function () use ($scope, $name, $type, $json, $userId, &$version): void {
            $version = $this->upsertDraft($scope, $name, $type, $json, $userId);
        });

        unset($this->loaded[$scope]);
        event(new BlockSaved($scope, $name, $type, $value, $userId));

        return $version;
    }

    /**
     * Saves a block's draft only when the stored version matches $expectedVersion
     * (or the stored value is already identical). Otherwise throws BlockWasChanged.
     *
     * @return int the block's new version
     *
     * @throws BlockWasChanged when someone else saved a newer, different version
     */
    // @mago-expect lint:excessive-parameter-list the block's key, type and value, expected version, and who saves it.
    public function saveDraftIfVersion(string $scope, string $name, string $type, mixed $value, int $expectedVersion, ?int $userId = null): int
    {
        $json = (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $version = 0;
        $changed = true;

        // The check and the write in one transaction, the row locked (SQLite: BEGIN IMMEDIATE locks the database).
        // shortcut: two first-ever saves of the same block at the same instant both pass (no row to lock yet); rare enough.
        $this->db->transaction(
            /** @throws BlockWasChanged */
            function () use ($scope, $name, $type, $json, $userId, $expectedVersion, &$version, &$changed): void {
                $lock = DatabaseDialect::SQLITE === $this->db->dialect() ? '' : ' FOR UPDATE';
                $row = $this->db->first("SELECT version, draft, value, has_draft FROM blocks WHERE scope = ? AND name = ?{$lock}", [$scope, $name]);
                $current = (int) ($row['version'] ?? 0);

                if ($current !== $expectedVersion) {
                    /** @var mixed $raw */
                    $raw = 1 === (int) ($row['has_draft'] ?? 0) ? $row['draft'] ?? null : $row['value'] ?? null;

                    // Same value already stored (e.g. session recovery from another tab): no conflict.
                    if (is_string($raw) && $raw === $json) {
                        $version = $current;
                        $changed = false;

                        return;
                    }

                    throw $this->changed($scope, $name);
                }

                $version = $this->upsertDraft($scope, $name, $type, $json, $userId);
            },
        );

        if ($changed) {
            unset($this->loaded[$scope]);
            event(new BlockSaved($scope, $name, $type, $value, $userId));
        }

        return $version;
    }

    /** Upserts a block's draft row and returns its updated version. */
    private function upsertDraft(string $scope, string $name, string $type, string $json, ?int $userId): int
    {
        $now = Db::now();

        // A draft equal to the published value is no draft (has_draft 0).
        $this->db->upsert(
            'blocks',
            [
                'scope' => $scope,
                'name' => $name,
                'type' => $type,
                'value' => null,
                'draft' => $json,
                'has_draft' => 1,
                'updated_at' => $now,
                'updated_by' => $userId,
                'version' => 1,
            ],
            ['scope', 'name'],
            [
                'type',
                'draft',
                'has_draft' => "CASE WHEN {$this->db->same('blocks.value', ':new.draft')} THEN 0 ELSE 1 END",
                'updated_at',
                'updated_by',
                'version' => ':old.version + 1',
            ],
        );

        return (int) $this->db->value('SELECT version FROM blocks WHERE scope = ? AND name = ?', [$scope, $name]);
    }

    /** What is stored of a block now, for a refused save. */
    private function changed(string $scope, string $name): BlockWasChanged
    {
        /** @var array{version: int|string, value: ?string, draft: ?string, has_draft: bool|int|string, updated_at: ?string, author_name: ?string, author_email: ?string}|null $row */
        $row = $this->db->first(
            'SELECT b.version, b.value, b.draft, b.has_draft, b.updated_at, u.name AS author_name, u.email AS author_email
             FROM blocks b LEFT JOIN users u ON u.id = b.updated_by WHERE b.scope = ? AND b.name = ?',
            [$scope, $name],
        );

        // Gone meanwhile (discarded, never published): nothing stored, version 0.
        if (null === $row) {
            return new BlockWasChanged(version: 0, value: null, updatedBy: null, updatedAt: null);
        }

        $raw = ValueType::yes($row['has_draft']) ? $row['draft'] : $row['value'];

        return new BlockWasChanged(
            version: (int) $row['version'],
            value: null === $raw ? null : json_decode($raw, associative: true),
            updatedBy: null === $row['author_name'] || '' === $row['author_name'] ? $row['author_email'] : $row['author_name'],
            updatedAt: $row['updated_at'],
        );
    }

    /** @return list<array{scope: string, name: string, type: string, updated_at: string}> */
    public function pending(): array
    {
        [$clause, $bindings] = $this->scopeFilter(null);

        /** @var list<array{scope: string, name: string, type: string, updated_at: string}> */
        return $this->db->all("SELECT scope, name, type, updated_at FROM blocks WHERE has_draft = 1{$clause} ORDER BY updated_at DESC", $bindings);
    }

    /**
     * Unpublished drafts with both their published and draft values decoded.
     *
     * @return list<array{scope: string, name: string, type: string, value: mixed, draft: mixed, updated_at: string}>
     */
    public function pendingWithValues(): array
    {
        /** @var list<array{scope: string, name: string, type: string, value: ?string, draft: ?string, updated_at: string}> $rows */
        $rows = $this->db->all('SELECT scope, name, type, value, draft, updated_at FROM blocks WHERE has_draft = 1 ORDER BY updated_at DESC');
        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'scope' => $row['scope'],
                'name' => $row['name'],
                'type' => $row['type'],
                'value' => null === $row['value'] ? null : json_decode($row['value'], associative: true),
                'draft' => null === $row['draft'] ? null : json_decode($row['draft'], associative: true),
                'updated_at' => $row['updated_at'],
            ];
        }

        return $items;
    }

    /** How many blocks have a draft. */
    public function pendingCount(): int
    {
        [$clause, $bindings] = $this->scopeFilter(null);

        return (int) $this->db->value("SELECT COUNT(*) FROM blocks WHERE has_draft = 1{$clause}", $bindings);
    }

    /**
     * Publishes all drafts, or only those of the given scopes.
     *
     * @param list<string>|null $scopes
     */
    public function publish(?array $scopes = null, ?int $userId = null): int
    {
        if ([] === $scopes) {
            return 0;
        }

        [$scopeClause, $bindings] = $this->scopeFilter($scopes);
        $where = "has_draft = 1{$scopeClause}";

        /** @var list<array{scope: string, name: string, draft: ?string}> $rows */
        $rows = [];
        $now = Db::now();

        $this->db->transaction(function () use (&$rows, $now, $userId, $where, $bindings): void {
            /** @var list<array{scope: string, name: string, draft: ?string}> $found */
            $found = $this->db->all("SELECT scope, name, draft FROM blocks WHERE {$where}", $bindings);
            $rows = $found;

            foreach ($rows as $row) {
                $this->db->insert('revisions', [
                    'scope' => $row['scope'],
                    'name' => $row['name'],
                    'value' => $row['draft'],
                    'created_at' => $now,
                    'created_by' => $userId,
                ]);
            }

            $this->db->run("UPDATE blocks SET value = draft, draft = NULL, has_draft = 0, updated_at = ? WHERE {$where}", [$now, ...$bindings]);
        });

        $this->loaded = [];
        $this->pruneRepeats(array_values(array_unique(array_column($rows, 'scope'))));

        if ([] !== $rows) {
            event(new BlocksPublished(count($rows), array_values(array_unique(array_column($rows, 'scope'))), $userId));
        }

        return count($rows);
    }

    /**
     * Fields of repeat items and sections that are neither in the published nor in the
     * draft order any more ("prices.x1y2.title" after x1y2 was removed).
     *
     * @param list<string> $scopes
     */
    private function pruneRepeats(array $scopes): void
    {
        foreach ($scopes as $scope) {
            /** @var list<array{name: string, value: ?string, draft: ?string}> $repeats */
            $repeats = $this->db->all("SELECT name, value, draft FROM blocks WHERE scope = ? AND type IN ('repeat', 'sections')", [$scope]);

            foreach ($repeats as $repeat) {
                $published = self::ids($repeat['value']);
                $drafted = self::ids($repeat['draft']);
                $prefix = "{$repeat['name']}.";
                /** @var list<string> $fields */
                $fields = array_column($this->db->all("SELECT name FROM blocks WHERE scope = ? AND {$this->db->like('name')}", [$scope, Db::escapeLike($prefix) . '%']), 'name');

                foreach ($fields as $field) {
                    $id = explode('.', substr($field, strlen($prefix)), limit: 2)[0];

                    if (! in_array($id, $published, strict: true) && ! in_array($id, $drafted, strict: true)) {
                        $this->db->run('DELETE FROM blocks WHERE scope = ? AND name = ?', [$scope, $field]);
                    }
                }
            }
        }
    }

    /**
     * The item ids of a repeat block's value (ids) or a sections block's ({id, type} items).
     *
     * @return list<string>
     */
    private static function ids(?string $json): array
    {
        /** @var mixed $items */
        $items = null === $json ? null : json_decode($json, associative: true);
        $ids = array_map(static fn (mixed $item): mixed => is_array($item) ? $item['id'] ?? null : $item, is_array($items) ? $items : []);

        return array_values(array_filter($ids, is_string(...)));
    }

    /** @param list<string>|null $scopes */
    public function discard(?array $scopes = null, ?int $userId = null): int
    {
        if ([] === $scopes) {
            return 0;
        }

        [$scopeClause, $bindings] = $this->scopeFilter($scopes);
        $where = "has_draft = 1{$scopeClause}";

        $count = 0;
        /** @var list<string> $discardedScopes */
        $discardedScopes = [];

        $this->db->transaction(function () use (&$count, &$discardedScopes, $where, $scopeClause, $bindings): void {
            $count = (int) $this->db->value("SELECT COUNT(*) FROM blocks WHERE {$where}", $bindings);
            /** @var list<string> $foundScopes */
            $foundScopes = array_column($this->db->all("SELECT DISTINCT scope FROM blocks WHERE {$where}", $bindings), 'scope');
            $discardedScopes = $foundScopes;
            // A new version: an editor still showing the discarded draft must not save over it unawares.
            $this->db->run("UPDATE blocks SET draft = NULL, has_draft = 0, version = version + 1 WHERE {$where}", $bindings);
            // Blocks that were never published and got discarded are removed entirely (only within the requested scopes).
            $this->db->run("DELETE FROM blocks WHERE value IS NULL AND has_draft = 0{$scopeClause}", $bindings);
        });
        $this->loaded = [];

        if ($count > 0) {
            event(new DraftsDiscarded($count, $discardedScopes, $userId));
        }

        return $count;
    }

    /**
     * SQL scope filter for pending/publish/discard: explicit scopes, or all active (non-trashed) scopes when null.
     *
     * @param list<string>|null $scopes
     * @return array{0: string, 1: list<string>}
     */
    private function scopeFilter(?array $scopes): array
    {
        if (null !== $scopes) {
            return [' AND scope IN (' . implode(',', array_fill(0, count($scopes), value: '?')) . ')', $scopes];
        }

        /** @var list<int|string> $trashedIds */
        $trashedIds = array_column($this->db->all('SELECT id FROM pages WHERE deleted_at IS NOT NULL'), 'id');

        if ([] === $trashedIds) {
            return ['', []];
        }

        $trashedScopes = array_map(static fn (int|string $id): string => 'page:' . (int) $id, $trashedIds);

        return [' AND scope NOT IN (' . implode(',', array_fill(0, count($trashedScopes), value: '?')) . ')', $trashedScopes];
    }

    /** @return list<array{id: int, value: mixed, created_at: string, author: ?string}> */
    public function revisions(string $scope, string $name, int $limit = 20): array
    {
        /** @var list<array{id: int|string, value: ?string, created_at: string, author_name: ?string, author_email: ?string}> $rows */
        $rows = $this->db->all(
            'SELECT r.id, r.value, r.created_at, u.name AS author_name, u.email AS author_email
             FROM revisions r LEFT JOIN users u ON u.id = r.created_by
             WHERE r.scope = ? AND r.name = ? ORDER BY r.id DESC LIMIT ' . max(1, min($limit, 100)),
            [$scope, $name],
        );

        $revisions = [];

        foreach ($rows as $r) {
            $revisions[] = [
                'id' => (int) $r['id'],
                'value' => json_decode($r['value'] ?? 'null', associative: true),
                'created_at' => $r['created_at'],
                'author' => '' === (string) $r['author_name'] ? $r['author_email'] : $r['author_name'],
            ];
        }

        return $revisions;
    }
}
