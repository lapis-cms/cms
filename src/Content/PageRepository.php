<?php

declare(strict_types=1);

namespace Lapis\Content;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\PageCreated;
use Lapis\Events\PageDeleted;
use Lapis\Events\PagesReordered;
use Lapis\Events\PageUpdated;
use Tempest\Container\Singleton;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_key_exists;
use function array_map;
use function array_values;
use function basename;
use function explode;
use function implode;
use function json_encode;
use function preg_replace;
use function strtolower;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function transliterator_transliterate;
use function trim;
use function ucfirst;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/** @phpstan-import-type PageRow from Page */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,too-many-methods the pages table: queries, paths and copies of the same rows.
final class PageRepository
{
    /** @var array<string, Page|null> */
    private array $byPath = [];

    /** The database. */
    public function __construct(
        private readonly Db $db,
    ) {}

    /** A page path as stored: lower case, no empty or dot segments, no outer slashes. */
    public static function normalizePath(string $path): string
    {
        $path = strtolower(trim($path));
        $path = (string) preg_replace('#/+#', replacement: '/', subject: $path);
        $segments = array_filter(explode('/', trim($path, characters: '/')), static fn (string $s): bool => '' !== $s);
        $segments = array_map(self::slugify(...), $segments);

        return implode('/', array_filter($segments, static fn (string $s): bool => '' !== $s));
    }

    /** Text as a URL segment: ASCII, lower case, dashes. */
    public static function slugify(string $text): string
    {
        $latin = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $text);
        $text = false === $latin ? $text : $latin;
        $text = (string) preg_replace('/[^a-z0-9]+/', replacement: '-', subject: strtolower($text));

        return trim($text, characters: '-');
    }

    /** The page with this id, null for none. */
    public function find(int $id): ?Page
    {
        /** @var PageRow|null $row */
        $row = $this->db->first('SELECT * FROM pages WHERE id = ?', [$id]);

        return null === $row ? null : Page::fromRow($row);
    }

    /** The page at a path, null for none (cached per request). */
    public function findByPath(string $path): ?Page
    {
        $path = trim($path, characters: '/');

        if (array_key_exists($path, $this->byPath)) {
            return $this->byPath[$path];
        }

        /** @var PageRow|null $row */
        $row = $this->db->first('SELECT * FROM pages WHERE path = ?', [$path]);

        return $this->byPath[$path] = null === $row ? null : Page::fromRow($row);
    }

    /**
     * @return list<Page>
     */
    // @mago-expect lint:excessive-parameter-list the filters of $cms->pages(), passed by name from templates.
    public function query(
        ?string $under = null,
        ?string $type = null,
        bool $includeDrafts = false,
        string $order = 'published_at DESC',
        int $limit = 0,
        int $offset = 0,
    ): array {
        [$where, $bindings] = $this->where($under, $type, $includeDrafts);

        $order = match ($order) {
            'title' => 'LOWER(title) ASC',
            'sort' => 'sort ASC, LOWER(title) ASC',
            'path' => 'path ASC',
            'updated' => 'updated_at DESC',
            'oldest' => 'COALESCE(published_at, created_at) ASC',
            default => 'COALESCE(published_at, created_at) DESC',
        };

        $sql = "SELECT * FROM pages{$where} ORDER BY {$order}" . ($limit > 0 ? " LIMIT {$limit} OFFSET {$offset}" : '');

        /** @var list<PageRow> $rows */
        $rows = $this->db->all($sql, $bindings);

        return array_map(Page::fromRow(...), $rows);
    }

    /** How many pages match the given filters. */
    public function count(?string $under = null, ?string $type = null, bool $includeDrafts = false): int
    {
        [$where, $bindings] = $this->where($under, $type, $includeDrafts);

        return (int) $this->db->value("SELECT COUNT(*) FROM pages{$where}", $bindings);
    }

    /**
     * SQL WHERE clause and bindings for page queries.
     *
     * @return array{0: string, 1: list<string>}
     */
    // @mago-expect lint:no-boolean-flag-parameter a filter of the query, matching query().
    private function where(?string $under, ?string $type, bool $includeDrafts): array
    {
        $where = [];
        $bindings = [];

        if (null !== $under) {
            $under = trim($under, characters: '/');
            $where[] = '' === $under ? "path != ''" : $this->db->like('path');

            if ('' !== $under) {
                $bindings[] = Db::escapeLike($under) . '/%';
            }
        }

        if (null !== $type) {
            $where[] = 'type = ?';
            $bindings[] = $type;
        }

        if (! $includeDrafts) {
            $where[] = "status = 'published'";
        }

        return [[] === $where ? '' : ' WHERE ' . implode(' AND ', $where), $bindings];
    }

    /** Creates a page record. */
    public function create(string $path, string $title, string $type = 'page', string $status = 'draft', string $description = ''): Page
    {
        $now = Db::now();
        $path = self::normalizePath($path);

        $id = $this->db->insert('pages', [
            'path' => $path,
            'type' => $type,
            'title' => $title,
            'description' => $description,
            'status' => $status,
            'meta' => '{}',
            'published_at' => 'published' === $status ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        unset($this->byPath[$path]);

        $page = new Page(
            id: $id,
            path: $path,
            type: $type,
            title: $title,
            description: $description,
            status: $status,
            publishedAt: 'published' === $status ? $now : null,
            createdAt: $now,
            updatedAt: $now,
        );
        event(new PageCreated($page));

        return $page;
    }

    /**
     * @param array{path?: string, type?: string, title?: string, description?: string, status?: string, sort?: int, meta?: array<array-key, mixed>} $changes
     *
     * @throws InvalidArgumentException the page is not stored (see ensure())
     */
    public function update(Page $page, array $changes): Page
    {
        $id = $page->id ?? throw new InvalidArgumentException('Only a stored page can be updated: ensure() it first.');
        $now = Db::now();
        $updated = new Page(
            id: $id,
            path: array_key_exists('path', $changes) ? self::normalizePath($changes['path']) : $page->path,
            type: $changes['type'] ?? $page->type,
            title: $changes['title'] ?? $page->title,
            description: $changes['description'] ?? $page->description,
            status: $changes['status'] ?? $page->status,
            sort: $changes['sort'] ?? $page->sort,
            meta: $changes['meta'] ?? $page->meta,
            publishedAt: $page->publishedAt ?? (($changes['status'] ?? null) === 'published' ? $now : null),
            createdAt: $page->createdAt,
            updatedAt: $now,
        );

        $values = ['updated_at' => $now];

        foreach ([
            'path' => $updated->path,
            'type' => $updated->type,
            'title' => $updated->title,
            'description' => $updated->description,
            'status' => $updated->status,
            'sort' => $updated->sort,
        ] as $column => $value) {
            if (! array_key_exists($column, $changes)) {
                continue;
            }

            $values[$column] = $value;
        }

        if (array_key_exists('meta', $changes)) {
            $values['meta'] = json_encode((object) $updated->meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        if ($updated->publishedAt !== $page->publishedAt) {
            $values['published_at'] = $updated->publishedAt;
        }

        $this->db->update('pages', $values, 'id = ?', [$id]);
        $this->byPath = [];
        event(new PageUpdated($updated, before: $page));

        return $updated;
    }

    /**
     * A hidden copy of a page with its content (published values and drafts).
     * The path gets "-copy" (and a number when taken).
     *
     * @throws InvalidArgumentException the page is not stored
     */
    public function duplicate(Page $page, ?string $path = null, ?string $title = null): Page
    {
        $base = self::normalizePath(null === $path ? "{$page->path}-copy" : $path);
        $path = $base;
        $taken = null !== $this->findByPath($path);

        for ($i = 2; $taken; $i++) {
            $path = "{$base}-{$i}";
            $taken = null !== $this->findByPath($path);
        }

        $meta = array_diff_key($page->meta, array_flip(['canonical', 'in_menu']));
        $copy = $this->create($path, $title ?? translate('lapis.content.title_copy', title: $page->title), $page->type, 'draft', $page->description);
        $copy = $this->update($copy, ['meta' => $meta, 'sort' => $page->sort]);

        $this->db->run(
            'INSERT INTO blocks (scope, name, type, value, draft, has_draft, updated_at, updated_by)
             SELECT ?, name, type, value, draft, has_draft, ?, updated_by FROM blocks WHERE scope = ?',
            [$copy->scope(), Db::now(), $page->scope()],
        );

        return $copy;
    }

    /** @param list<int> $ids the new order */
    public function reorder(array $ids): void
    {
        $this->db->transaction(function () use ($ids): void {
            foreach (array_values($ids) as $position => $id) {
                $this->db->run('UPDATE pages SET sort = ? WHERE id = ?', [($position + 1) * 10, (int) $id]);
            }
        });

        $this->byPath = [];
        event(new PagesReordered(array_map('intval', array_values($ids))));
    }

    /** Deletes a page with its blocks. */
    public function delete(Page $page): void
    {
        $this->db->transaction(function () use ($page): void {
            $this->db->run('DELETE FROM blocks WHERE scope = ?', [$page->scope()]);
            $this->db->run('DELETE FROM pages WHERE id = ?', [$page->id]);
        });

        $this->byPath = [];
        event(new PageDeleted($page));
    }

    /**
     * Static file pages get their record when first edited. Blocks saved before
     * that (scope `path:…`) are moved over to the new page scope.
     */
    public function ensure(string $path, string $title = ''): Page
    {
        $path = trim($path, characters: '/');

        $page = $this->findByPath($path);

        if (null !== $page) {
            return $page;
        }

        if ('' === $title) {
            $title = '' === $path ? translate('lapis.common.home') : ucfirst(basename($path));
        }

        $page = $this->create($path, $title, status: 'published');
        $this->db->run('UPDATE blocks SET scope = ? WHERE scope = ?', [$page->scope(), "path:{$path}"]);

        return $page;
    }
}
