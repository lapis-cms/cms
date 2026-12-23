<?php

declare(strict_types=1);

namespace Lapis\Content;

use InvalidArgumentException;
use Lapis\Database\Db;
use Lapis\Events\PageCreated;
use Lapis\Events\PageDeleted;
use Lapis\Events\PageRestored;
use Lapis\Events\PagesReordered;
use Lapis\Events\PageTrashed;
use Lapis\Events\PageUpdated;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;

use function array_chunk;
use function array_column;
use function array_diff_key;
use function array_fill;
use function array_filter;
use function array_flip;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_pop;
use function array_unique;
use function array_values;
use function basename;
use function bin2hex;
use function count;
use function explode;
use function gmdate;
use function html_entity_decode;
use function implode;
use function intdiv;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function ltrim;
use function max;
use function mb_stripos;
use function mb_strlen;
use function mb_strpos;
use function mb_strrpos;
use function mb_substr;
use function preg_replace;
use function random_bytes;
use function strip_tags;
use function strtolower;
use function strtotime;
use function Tempest\Clock\now;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function transliterator_transliterate;
use function trim;
use function ucfirst;

use const ENT_HTML5;
use const ENT_QUOTES;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * @phpstan-import-type PageRow from Page
 * @phpstan-type SearchMatch array{block: ?string, snippet: string, draft: bool}
 * @phpstan-type SearchBlockRow array{scope: string, name: string, type: string, value: ?string, draft: ?string, has_draft: bool|int|string}
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the pages table: queries, paths and copies of the same rows.
final class PageRepository
{
    /** @var array<string, Page|null> */
    private array $byPath = [];

    /** The database, the site's configuration and the content language. */
    public function __construct(
        private readonly Db $db,
        private readonly LapisConfig $config,
        private readonly LocaleContext $locales,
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

    /** The active page with this id, null for none. */
    public function find(int $id): ?Page
    {
        /** @var PageRow|null $row */
        $row = $this->db->first('SELECT * FROM pages WHERE id = ? AND deleted_at IS NULL', [$id]);

        return null === $row ? null : Page::fromRow($row);
    }

    /** The trashed page with this id, null for none. */
    public function findTrashed(int $id): ?Page
    {
        /** @var PageRow|null $row */
        $row = $this->db->first('SELECT * FROM pages WHERE id = ? AND deleted_at IS NOT NULL', [$id]);

        return null === $row ? null : Page::fromRow($row);
    }

    /** The active page at a path in a language (default: the current one), null for none (cached per request). */
    public function findByPath(string $path, ?string $locale = null): ?Page
    {
        $path = trim($path, characters: '/');
        $loc = $locale ?? $this->locales->current();
        $key = "{$loc}\0{$path}";

        if (array_key_exists($key, $this->byPath)) {
            return $this->byPath[$key];
        }

        // Pages stored before the site was multilingual have no language: they are the default language's.
        /** @var PageRow|null $row */
        $row = $this->db->first("SELECT * FROM pages WHERE path = ? AND deleted_at IS NULL AND {$this->localeFilter($loc)}", [$path, $loc]);

        if (null !== $row) {
            $this->loadBreadcrumbs($path, $loc);
        }

        return $this->byPath[$key] = null === $row ? null : Page::fromRow($row);
    }

    /** Share one lookup across the template and JSON-LD for deeply nested pages. */
    private function loadBreadcrumbs(string $path, string $locale): void
    {
        $segments = explode('/', $path);
        array_pop($segments);
        $prefix = '';
        $missing = [];

        foreach ($segments as $segment) {
            $prefix = ltrim("{$prefix}/{$segment}", characters: '/');

            if (! array_key_exists("{$locale}\0{$prefix}", $this->byPath)) {
                $missing[] = $prefix;
            }
        }

        if (count($missing) < 2) {
            return;
        }

        foreach (array_chunk($missing, length: 200) as $paths) {
            $slots = implode(',', array_fill(0, count($paths), value: '?'));
            foreach ($paths as $parent) {
                $this->byPath["{$locale}\0{$parent}"] = null;
            }

            /** @var list<PageRow> $rows */
            $rows = $this->db->all("SELECT * FROM pages WHERE path IN ({$slots}) AND deleted_at IS NULL AND {$this->localeFilter($locale)}", [...$paths, $locale]);

            foreach ($rows as $row) {
                $this->byPath["{$locale}\0{$row['path']}"] = Page::fromRow($row);
            }
        }
    }

    /** The most recently trashed page at a path in a language (default: the current one), null for none. */
    public function findTrashedByPath(string $path, ?string $locale = null): ?Page
    {
        $path = trim($path, characters: '/');
        $loc = $locale ?? $this->locales->current();

        /** @var PageRow|null $row */
        $row = $this->db->first(
            "SELECT * FROM pages WHERE path = ? AND deleted_at IS NOT NULL AND {$this->localeFilter($loc)} ORDER BY deleted_at DESC, id DESC",
            [$path, $loc],
        );

        return null === $row ? null : Page::fromRow($row);
    }

    /**
     * The SQL condition for pages in a language: the default one also takes the language-less rows.
     *
     * @mutation-free
     */
    private function localeFilter(string $locale): string
    {
        return $locale === $this->config->locale ? "(locale = ? OR locale = '')" : 'locale = ?';
    }

    /**
     * @param ?string $locale a language; null: the current one; 'all': every language
     *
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
        ?string $locale = null,
    ): array {
        [$where, $bindings] = $this->where($under, $type, $includeDrafts, $locale);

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

    /**
     * How many pages match the given filters.
     *
     * @param ?string $locale a language; null: the current one; 'all': every language
     */
    public function count(?string $under = null, ?string $type = null, bool $includeDrafts = false, ?string $locale = null): int
    {
        [$where, $bindings] = $this->where($under, $type, $includeDrafts, $locale);

        return (int) $this->db->value("SELECT COUNT(*) FROM pages{$where}", $bindings);
    }

    /**
     * Pages currently in the trash, newest deletion first.
     *
     * @param ?string $locale a language; null: the current one; 'all': every language
     *
     * @return list<Page>
     */
    public function trashed(?string $locale = null): array
    {
        [$where, $bindings] = $this->trashedWhere($locale);
        /** @var list<PageRow> $rows */
        $rows = $this->db->all("SELECT * FROM pages{$where} ORDER BY deleted_at DESC, id DESC", $bindings);

        return array_map(Page::fromRow(...), $rows);
    }

    /**
     * How many pages are currently in the trash.
     *
     * @param ?string $locale a language; null: the current one; 'all': every language
     */
    public function trashedCount(?string $locale = null): int
    {
        [$where, $bindings] = $this->trashedWhere($locale);

        return (int) $this->db->value("SELECT COUNT(*) FROM pages{$where}", $bindings);
    }

    /**
     * SQL WHERE clause and bindings for trashed page queries.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function trashedWhere(?string $locale): array
    {
        $where = ['deleted_at IS NOT NULL'];
        $bindings = [];

        if ('all' !== $locale) {
            $loc = $locale ?? $this->locales->current();
            $where[] = $this->localeFilter($loc);
            $bindings[] = $loc;
        }

        return [' WHERE ' . implode(' AND ', $where), $bindings];
    }

    /**
     * SQL WHERE clause and bindings for page queries.
     *
     * @return array{0: string, 1: list<string>}
     */
    // @mago-expect lint:no-boolean-flag-parameter a filter of the query, matching query().
    private function where(?string $under, ?string $type, bool $includeDrafts, ?string $locale): array
    {
        $where = ['deleted_at IS NULL'];
        $bindings = [];

        if ('all' !== $locale) {
            $loc = $locale ?? $this->locales->current();
            $where[] = $this->localeFilter($loc);
            $bindings[] = $loc;
        }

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

        return [' WHERE ' . implode(' AND ', $where), $bindings];
    }

    /**
     * Creates a page record in a language (default: the current one).
     *
     * @throws InvalidArgumentException the language is not configured
     */
    // @mago-expect lint:excessive-parameter-list the columns of a new page record, passed by name.
    public function create(
        string $path,
        string $title,
        string $type = 'page',
        string $status = 'draft',
        string $description = '',
        ?string $locale = null,
        ?string $translationGroup = null,
    ): Page {
        $loc = $locale ?? $this->locales->current();

        if (! $this->config->hasLocale($loc)) {
            throw new InvalidArgumentException("Unknown locale '{$loc}'.");
        }

        $now = Db::now();
        $path = self::normalizePath($path);
        $existing = $this->findByPath($path, $loc);

        if (null !== $existing) {
            throw new PagePathConflict(translate('lapis.http.page_already_exists_at_path', path: $path));
        }

        $id = $this->db->insert('pages', [
            'path' => $path,
            'locale' => $loc,
            'translation_group' => $translationGroup,
            'type' => $type,
            'title' => $title,
            'description' => $description,
            'status' => $status,
            'meta' => '{}',
            'published_at' => 'published' === $status ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        unset($this->byPath["{$loc}\0{$path}"]);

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
            locale: $loc,
            translationGroup: $translationGroup,
        );
        event(new PageCreated($page));

        return $page;
    }

    /**
     * @param array{path?: string, type?: string, title?: string, description?: string, status?: string, sort?: int, meta?: array<array-key, mixed>, locale?: string, translation_group?: ?string, unpublish_at?: ?int} $changes
     *
     * @throws InvalidArgumentException the page is not stored (see ensure()), or the language is not configured
     */
    // @mago-expect lint:halstead one column per changed field of the page record.
    public function update(Page $page, array $changes): Page
    {
        $id = $page->id ?? throw new InvalidArgumentException('Only a stored page can be updated: ensure() it first.');

        if (array_key_exists('locale', $changes) && ! $this->config->hasLocale($changes['locale'])) {
            throw new InvalidArgumentException("Unknown locale '{$changes['locale']}'.");
        }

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
            locale: $changes['locale'] ?? $page->locale,
            translationGroup: array_key_exists('translation_group', $changes) ? $changes['translation_group'] : $page->translationGroup,
            unpublishAt: array_key_exists('unpublish_at', $changes) ? $changes['unpublish_at'] : $page->unpublishAt,
        );

        if ($updated->path !== $page->path || $updated->locale !== $page->locale) {
            $occupant = $this->findByPath($updated->path, $updated->locale);

            if (null !== $occupant && $occupant->id !== $id) {
                throw new PagePathConflict(translate('lapis.http.page_already_exists_at_path', path: $updated->path));
            }
        }

        $values = ['updated_at' => $now];

        foreach ([
            'path' => $updated->path,
            'type' => $updated->type,
            'title' => $updated->title,
            'description' => $updated->description,
            'status' => $updated->status,
            'sort' => $updated->sort,
            'locale' => $updated->locale,
            'translation_group' => $updated->translationGroup,
            'unpublish_at' => $updated->unpublishAt,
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
     * The path gets "-copy" (and a number when taken); into another language the page's own path is kept
     * when free there. A copy is intentionally never linked as a translation.
     *
     * @throws InvalidArgumentException the page is not stored, or the language is not configured
     */
    public function duplicate(Page $page, ?string $path = null, ?string $title = null, ?string $targetLocale = null): Page
    {
        $locale = $targetLocale ?? $page->locale;

        if (! $this->config->hasLocale($locale)) {
            throw new InvalidArgumentException("Unknown language '{$locale}'.");
        }

        $default = $locale === $page->locale ? "{$page->path}-copy" : $page->path;
        $base = self::normalizePath($path ?? $default);
        $path = $base;
        $taken = null !== $this->findByPath($path, $locale);

        for ($i = 2; $taken; $i++) {
            $path = "{$base}-{$i}";
            $taken = null !== $this->findByPath($path, $locale);
        }

        $meta = array_diff_key($page->meta, array_flip(['canonical', 'in_menu']));
        $copy = $this->create(
            $path,
            $title ?? translate('lapis.content.title_copy', title: $page->title),
            $page->type,
            'draft',
            $page->description,
            $locale,
            translationGroup: null,
        );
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

    /**
     * Soft-deletes a page (moves it to the trash), keeping its blocks and revisions intact.
     *
     * @throws InvalidArgumentException no active page matches
     */
    public function trash(Page|string $page, ?int $deletedBy = null, ?string $locale = null): Page
    {
        $target = $this->resolveActive($page, $locale);
        $now = Db::now();
        $id = (int) $target->id;

        $this->db->update('pages', ['deleted_at' => $now, 'deleted_by' => $deletedBy, 'unpublish_at' => null], 'id = ?', [$id]);
        $this->byPath = [];

        $trashed = $this->findTrashed($id) ?? new Page(
            id: $id,
            path: $target->path,
            type: $target->type,
            title: $target->title,
            description: $target->description,
            status: $target->status,
            sort: $target->sort,
            meta: $target->meta,
            publishedAt: $target->publishedAt,
            createdAt: $target->createdAt,
            updatedAt: $target->updatedAt,
            locale: $target->locale,
            translationGroup: $target->translationGroup,
            deletedAt: $now,
            deletedBy: $deletedBy,
        );
        event(new PageTrashed($trashed));

        return $trashed;
    }

    /**
     * Restores a trashed page with its blocks and revisions intact.
     *
     * @throws PagePathConflict another active page already occupies the path in this language
     * @throws InvalidArgumentException no trashed page matches
     */
    public function restore(Page|string $page, ?string $locale = null): Page
    {
        $target = $this->resolveTrashed($page, $locale);
        $id = (int) $target->id;
        $restored = null;

        $this->db->transaction(
            /** @throws PagePathConflict */
            function () use ($target, $id, &$restored): void {
                $this->byPath = [];
                $occupant = $this->findByPath($target->path, $target->locale);

                if (null !== $occupant) {
                    throw new PagePathConflict(translate('lapis.http.page_restore_conflict', path: $target->path));
                }

                $values = ['deleted_at' => null, 'deleted_by' => null];
                $slotTaken = null !== $target->translationGroup && $this->translationSlotTaken($target->translationGroup, $target->locale, $id);

                // If another active page took this translation slot while the page was trashed, unlink on restore.
                if ($slotTaken) {
                    $values['translation_group'] = null;
                }

                $this->db->update('pages', $values, 'id = ?', [$id]);
                $this->byPath = [];
                $restored = $this->find($id);
            },
        );

        $restored ??= $this->find($id) ?? throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
        event(new PageRestored($restored));

        return $restored;
    }

    /**
     * Permanently deletes a trashed page with its blocks, revisions and schedules.
     *
     * @throws InvalidArgumentException no trashed page matches
     */
    public function purge(Page|string $page, ?string $locale = null): void
    {
        $this->hardDelete($this->resolveTrashed($page, $locale));
    }

    /**
     * Permanently deletes trashed pages older than $days; returns how many were purged.
     *
     * @throws InvalidArgumentException negative retention period
     */
    public function pruneTrash(int $days = 30): int
    {
        if ($days < 0) {
            throw new InvalidArgumentException('Retention days must be 0 or greater.');
        }

        $cutoff = gmdate('Y-m-d H:i:s', now()->getTimestamp()->getSeconds() - ($days * 86_400));
        /** @var list<PageRow> $rows */
        $rows = $this->db->all('SELECT * FROM pages WHERE deleted_at IS NOT NULL AND deleted_at < ? ORDER BY deleted_at ASC, id ASC', [$cutoff]);

        foreach ($rows as $row) {
            $this->hardDelete(Page::fromRow($row));
        }

        return count($rows);
    }

    /** Permanently deletes a page with its blocks, revisions and schedules. */
    public function delete(Page $page): void
    {
        $this->hardDelete($page);
    }

    /** Hard-deletes a page record along with its blocks, revisions and schedules. */
    private function hardDelete(Page $page): void
    {
        $this->db->transaction(function () use ($page): void {
            $scope = $page->scope();
            $this->db->run('DELETE FROM blocks WHERE scope = ?', [$scope]);
            $this->db->run('DELETE FROM revisions WHERE scope = ?', [$scope]);
            $this->db->run('DELETE FROM schedules WHERE scope = ?', [$scope]);
            $this->db->run('DELETE FROM pages WHERE id = ?', [$page->id]);
        });

        $this->byPath = [];
        event(new PageDeleted($page));
    }

    /**
     * Resolves an active (non-trashed) page by instance or path.
     *
     * @throws InvalidArgumentException no active page matches
     */
    private function resolveActive(Page|string $page, ?string $locale = null): Page
    {
        if ($page instanceof Page) {
            if (! $page->exists() || $page->isTrashed()) {
                throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
            }

            return $this->find((int) $page->id) ?? throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
        }

        return $this->findByPath(trim($page, characters: '/'), $locale) ?? throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
    }

    /**
     * Resolves a trashed page by instance or path.
     *
     * @throws InvalidArgumentException no trashed page matches
     */
    private function resolveTrashed(Page|string $page, ?string $locale = null): Page
    {
        if ($page instanceof Page) {
            if (! $page->exists()) {
                throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
            }

            return $this->findTrashed((int) $page->id) ?? throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
        }

        return $this->findTrashedByPath(trim($page, characters: '/'), $locale) ?? throw new InvalidArgumentException(translate('lapis.http.page_not_found'));
    }

    /** Whether an active page already occupies this language slot in the translation group. */
    private function translationSlotTaken(string $group, string $locale, int $excludeId): bool
    {
        return null !== $this->db->value('SELECT id FROM pages WHERE translation_group = ? AND locale = ? AND deleted_at IS NULL AND id <> ?', [$group, $locale, $excludeId]);
    }

    /**
     * Static file pages get their record when first edited. Blocks saved before
     * that (scope `path:…`, `path:{locale}:…` outside the default language) are moved over to the new page scope.
     *
     * @throws InvalidArgumentException the language is not configured
     */
    public function ensure(string $path, string $title = '', ?string $locale = null): Page
    {
        $path = trim($path, characters: '/');
        $loc = $locale ?? $this->locales->current();

        $page = $this->findByPath($path, $loc);

        if (null !== $page) {
            return $page;
        }

        if ('' === $title) {
            $title = '' === $path ? translate('lapis.common.home') : ucfirst(basename($path));
        }

        $page = $this->create($path, $title, status: 'published', locale: $loc);
        $virtual = $loc === $this->config->locale ? "path:{$path}" : "path:{$loc}:{$path}";
        $this->db->run('UPDATE blocks SET scope = ? WHERE scope = ?', [$page->scope(), $virtual]);

        return $page;
    }

    /**
     * The stored translations of a page by language, itself included: pages sharing its translation group.
     *
     * @return array<string, Page> locale => page; empty for a page that is not stored
     */
    public function translations(Page $page): array
    {
        if (! $page->exists() || $page->isTrashed()) {
            return [];
        }

        if (null === $page->translationGroup) {
            return [$page->locale => $page];
        }

        /** @var list<PageRow> $rows */
        $rows = $this->db->all('SELECT * FROM pages WHERE translation_group = ? AND deleted_at IS NULL', [$page->translationGroup]);
        $found = [];

        foreach ($rows as $row) {
            $translation = Page::fromRow($row);
            $found[$translation->locale] = $translation;
        }

        return $found;
    }

    /**
     * Which translations are outdated: the default-language page of their group was published after them.
     * A page's last change is its latest block publish, else its publish (or creation) time.
     * Two queries for all groups (or one group), however many pages there are.
     *
     * @return array<int, array{stale: bool, sourceUpdatedAt: ?int}> by page id; the default-language page is never stale
     */
    public function staleness(?string $group = null): array
    {
        if (! $this->config->isMultilingual()) {
            return [];
        }

        $where = 'translation_group IS NOT NULL AND deleted_at IS NULL' . (null === $group ? '' : ' AND translation_group = ?');

        /** @var list<array{id: int|string, locale: string, status: string, at: ?string, translation_group: string}> $rows */
        $rows = $this->db->all(
            "SELECT id, translation_group, locale, status, COALESCE(published_at, created_at) AS at FROM pages WHERE {$where}",
            null === $group ? [] : [$group],
        );

        if ([] === $rows) {
            return [];
        }

        $scopes = [];

        foreach ($rows as $row) {
            $scopes[] = "page:{$row['id']}";
        }

        /** @var list<array{scope: string, at: string}> $revisions */
        $revisions = $this->db->all(
            'SELECT scope, MAX(created_at) AS at FROM revisions WHERE scope IN (' . implode(',', array_fill(0, count($scopes), value: '?')) . ') GROUP BY scope',
            $scopes,
        );
        $published = array_column($revisions, 'at', 'scope');
        $default = $this->config->locale;
        $source = [];
        $times = [];

        foreach ($rows as $row) {
            $at = max($row['at'] ?? '', $published["page:{$row['id']}"] ?? '');
            $times[(int) $row['id']] = $at;

            if ($row['locale'] === $default && 'published' === $row['status']) {
                $source[$row['translation_group']] = $at;
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $from = $source[$row['translation_group']] ?? null;
            $isStale = null !== $from && $row['locale'] !== $default && $from > ($times[(int) $row['id']] ?? '');
            $result[(int) $row['id']] = ['stale' => $isStale, 'sourceUpdatedAt' => null === $from || $row['locale'] === $default ? null : (int) strtotime("{$from} UTC")];
        }

        return $result;
    }

    /**
     * A draft translation of a page in another language, in the same translation group;
     * its blocks are copied unless $copyBlocks is false. The path is the page's own unless given.
     *
     * @throws InvalidArgumentException the page is not stored, the language is not configured or the page's own,
     *                                  the page has a translation in it already, or the path is taken there
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the blocks are copied: an option of the translation copy, passed by name.
    public function duplicateToLocale(Page $source, string $targetLocale, ?string $path = null, ?string $title = null, bool $copyBlocks = true): Page
    {
        if (! $source->exists()) {
            throw new InvalidArgumentException('Only a stored page can be translated: ensure() it first.');
        }

        // Reload in case the caller still holds an older readonly copy before a translation group was assigned.
        $source = $this->find((int) $source->id) ?? throw new InvalidArgumentException('Only a stored page can be translated: ensure() it first.');

        if (! $this->config->hasLocale($targetLocale) || $targetLocale === $source->locale) {
            throw new InvalidArgumentException("Cannot translate into '{$targetLocale}': unknown, or the page's own language.");
        }

        $existing = $this->translations($source);

        if (array_key_exists($targetLocale, $existing)) {
            throw new InvalidArgumentException("The page has a '{$targetLocale}' translation already.");
        }

        $targetPath = self::normalizePath($path ?? $source->path);
        $occupant = $this->findByPath($targetPath, $targetLocale);

        if (null !== $occupant) {
            throw new InvalidArgumentException("The path '{$targetPath}' is taken in '{$targetLocale}'.");
        }

        $group = $source->translationGroup ?? bin2hex(random_bytes(16));
        $meta = array_diff_key($source->meta, array_flip(['canonical', 'in_menu']));
        $copy = $this->create($targetPath, $title ?? $source->title, $source->type, 'draft', $source->description, $targetLocale, $group);
        $copy = $this->update($copy, ['meta' => $meta, 'sort' => $source->sort]);

        if (null === $source->translationGroup) {
            $this->update($source, ['translation_group' => $group]);
        }

        if ($copyBlocks) {
            $this->db->run(
                'INSERT INTO blocks (scope, name, type, value, draft, has_draft, updated_at, updated_by)
                 SELECT ?, name, type, value, draft, has_draft, ?, updated_by FROM blocks WHERE scope = ?',
                [$copy->scope(), Db::now(), $source->scope()],
            );
        }

        return $copy;
    }

    /**
     * Makes two stored pages translations of each other (their groups merge); returns the group.
     *
     * @throws InvalidArgumentException a page is not stored, or the merged group would have two pages in a language
     */
    public function linkTranslations(Page $first, Page $second): string
    {
        if (! $first->exists() || ! $second->exists()) {
            throw new InvalidArgumentException('Only stored pages can be linked: ensure() them first.');
        }

        // Reload both so chained linkTranslations($a, $b); linkTranslations($a, $c) merges into one group.
        $first = $this->find((int) $first->id) ?? throw new InvalidArgumentException('Only stored pages can be linked: ensure() them first.');
        $second = $this->find((int) $second->id) ?? throw new InvalidArgumentException('Only stored pages can be linked: ensure() them first.');

        $firstGroup = $this->translations($first);
        $secondGroup = $this->translations($second);

        if (null !== $first->translationGroup && $first->translationGroup === $second->translationGroup) {
            return $first->translationGroup;
        }

        $clash = array_intersect_key($firstGroup, $secondGroup);

        if ([] !== $clash) {
            throw new InvalidArgumentException("Both groups have a page in '" . implode("', '", array_keys($clash)) . "'.");
        }

        $group = $first->translationGroup ?? $second->translationGroup ?? bin2hex(random_bytes(16));

        foreach ([...$firstGroup, ...$secondGroup] as $page) {
            if ($page->translationGroup === $group) {
                continue;
            }

            $this->update($page, ['translation_group' => $group]);
        }

        return $group;
    }

    /**
     * Takes a page out of its translation group.
     *
     * @throws InvalidArgumentException the page is not stored
     */
    public function unlinkTranslation(Page $page): Page
    {
        return $this->update($page, ['translation_group' => null]);
    }

    /**
     * Searches active (non-trashed) pages by title, path, description, and block content (published and draft).
     *
     * @param ?string $locale a language; null: the current one; 'all': every language
     * @param ?string $status optional status filter ('published' or 'draft')
     *
     * @return list<array{page: Page, match: SearchMatch}>
     */
    public function search(string $query, ?string $locale = null, ?string $status = null): array
    {
        $query = trim($query);

        if ('' === $query) {
            return [];
        }

        $pages = $this->query(includeDrafts: true, order: 'path', locale: $locale);

        if (null !== $status && '' !== $status) {
            $pages = array_values(array_filter($pages, static fn (Page $page): bool => $page->status === $status));
        }

        if ([] === $pages) {
            return [];
        }

        $scopes = array_map(static fn (Page $page): string => $page->scope(), $pages);
        $blocksByScope = $this->blocksForScopes($scopes);
        $results = [];

        foreach ($pages as $page) {
            $match = self::matchPage($page, $blocksByScope[$page->scope()] ?? [], $query);

            if (null !== $match) {
                $results[] = ['page' => $page, 'match' => $match];
            }
        }

        return $results;
    }

    /**
     * Loads block rows grouped by scope for the given scopes.
     *
     * @param list<string> $scopes
     *
     * @return array<string, list<SearchBlockRow>>
     */
    public function blocksForScopes(array $scopes): array
    {
        $unique = array_values(array_unique($scopes));

        if ([] === $unique) {
            return [];
        }

        $grouped = [];

        foreach (array_chunk($unique, length: 200) as $chunk) {
            $placeholders = implode(',', array_fill(0, count($chunk), value: '?'));

            /** @var list<SearchBlockRow> $rows */
            $rows = $this->db->all("SELECT scope, name, type, value, draft, has_draft FROM blocks WHERE scope IN ({$placeholders}) ORDER BY name ASC", $chunk);

            foreach ($rows as $row) {
                $grouped[$row['scope']][] = $row;
            }
        }

        return $grouped;
    }

    /**
     * Matches a query against a page's metadata and blocks, returning the first match with a plain-text snippet.
     *
     * @param list<SearchBlockRow> $blocks
     *
     * @return ?SearchMatch
     */
    public static function matchPage(Page $page, array $blocks, string $query): ?array
    {
        foreach ([$page->title, $page->path, $page->description] as $field) {
            if ('' !== $field && false !== mb_stripos($field, $query, encoding: 'UTF-8')) {
                return [
                    'block' => null,
                    'snippet' => self::snippet($field, $query),
                    'draft' => false,
                ];
            }
        }

        foreach ($blocks as $block) {
            if (null !== $block['value']) {
                $text = self::extractBlockText($block['value'], $block['type']);

                if ('' !== $text && false !== mb_stripos($text, $query, encoding: 'UTF-8')) {
                    return [
                        'block' => $block['name'],
                        'snippet' => self::snippet($text, $query),
                        'draft' => false,
                    ];
                }
            }

            if (ValueType::yes($block['has_draft']) && null !== $block['draft']) {
                $text = self::extractBlockText($block['draft'], $block['type']);

                if ('' !== $text && false !== mb_stripos($text, $query, encoding: 'UTF-8')) {
                    return [
                        'block' => $block['name'],
                        'snippet' => self::snippet($text, $query),
                        'draft' => true,
                    ];
                }
            }
        }

        return null;
    }

    /** Extracts searchable plain text from a JSON-encoded block value. */
    private static function extractBlockText(string $raw, string $type): string
    {
        /** @var mixed $decoded */
        $decoded = json_decode($raw, associative: true);

        if (null === $decoded && 'null' !== trim($raw)) {
            $decoded = $raw;
        }

        if ('sections' === $type && is_array($decoded) && self::isSectionDescriptorList($decoded)) {
            return '';
        }

        $parts = [];
        self::collectText($decoded, $parts);

        return trim(implode(' ', $parts));
    }

    /**
     * Whether an array is purely a sections order list of {id, type} items whose content lives in child blocks.
     *
     * @param array<array-key, mixed> $items
     *
     * @pure
     */
    private static function isSectionDescriptorList(array $items): bool
    {
        foreach (array_keys($items) as $key) {
            if (! is_array($items[$key] ?? null) || [] !== array_diff_key($items[$key], ['id' => true, 'type' => true])) {
                return false;
            }
        }

        return [] !== $items;
    }

    /**
     * Recursively collects plain-text strings from a decoded block value.
     *
     * @param list<string> $parts
     */
    private static function collectText(mixed $value, array &$parts): void
    {
        if (is_string($value)) {
            $clean = self::stripHtml($value);

            if ('' !== $clean) {
                $parts[] = $clean;
            }

            return;
        }

        if (! is_array($value)) {
            return;
        }

        foreach (array_keys($value) as $key) {
            self::collectText($value[$key] ?? null, $parts);
        }
    }

    /** Strips HTML tags cleanly, preserving word boundaries across block elements and decoding entities. */
    private static function stripHtml(string $value): string
    {
        $spaced = (string) preg_replace(
            '/<(?:br|\/?(?:p|div|li|h[1-6]|tr|td|th|blockquote|hr|ul|ol|section|article))\b[^>]*>/i',
            replacement: ' ',
            subject: $value,
        );
        $plain = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, encoding: 'UTF-8');

        return trim((string) preg_replace('/\s+/u', replacement: ' ', subject: $plain));
    }

    /** Builds a ~100-character plain-text excerpt centered around the first match of $query. */
    private static function snippet(string $text, string $query, int $maxLength = 100): string
    {
        $textLen = mb_strlen($text, encoding: 'UTF-8');

        if ($textLen <= $maxLength) {
            return $text;
        }

        $pos = mb_stripos($text, $query, encoding: 'UTF-8');

        if (false === $pos) {
            return trim(mb_substr($text, start: 0, length: $maxLength, encoding: 'UTF-8')) . '…';
        }

        $queryLen = mb_strlen($query, encoding: 'UTF-8');
        $half = max(0, intdiv($maxLength - $queryLen, num2: 2));
        $start = max(0, $pos - $half);

        if (($start + $maxLength) > $textLen) {
            $start = max(0, $textLen - $maxLength);
        }

        $slice = mb_substr($text, start: $start, length: $maxLength, encoding: 'UTF-8');
        $hasLeading = $start > 0;
        $hasTrailing = ($start + $maxLength) < $textLen;
        $slice = self::trimSnippetEdges($slice, $pos - $start, $queryLen, $hasLeading, $hasTrailing);

        return ($hasLeading ? '…' : '') . trim($slice) . ($hasTrailing ? '…' : '');
    }

    /** Trims partial words at the truncated edges of a snippet without cutting the matched term. */
    // @mago-expect lint:no-boolean-flag-parameter edge truncation flags for the leading and trailing snippet bounds.
    private static function trimSnippetEdges(string $slice, int $matchOffset, int $queryLen, bool $hasLeading, bool $hasTrailing): string
    {
        if ($hasLeading) {
            $space = mb_strpos($slice, needle: ' ', encoding: 'UTF-8');

            if (false !== $space && $space <= 15 && $space < $matchOffset) {
                $slice = mb_substr($slice, start: $space + 1, encoding: 'UTF-8');
                $matchOffset -= $space + 1;
            }
        }

        if ($hasTrailing) {
            $sliceLen = mb_strlen($slice, encoding: 'UTF-8');
            $lastSpace = mb_strrpos($slice, needle: ' ', encoding: 'UTF-8');

            if (false !== $lastSpace && $lastSpace >= ($sliceLen - 15) && $lastSpace >= ($matchOffset + $queryLen)) {
                $slice = mb_substr($slice, start: 0, length: $lastSpace, encoding: 'UTF-8');
            }
        }

        return $slice;
    }
}
