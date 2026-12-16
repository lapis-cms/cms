<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Content\Page;
use Lapis\Content\PagePathConflict;
use Lapis\Content\PageRepository;
use Lapis\Content\Preview;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Routing\FileRoute;
use Lapis\Routing\FileRouter;
use Lapis\Routing\RouteFile;
use Lapis\Seo\Seo;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Delete;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_map;
use function array_values;
use function basename;
use function in_array;
use function is_array;
use function is_numeric;
use function is_scalar;
use function is_string;
use function ksort;
use function ltrim;
use function max;
use function min;
use function preg_match;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;
use function ucfirst;

/**
 * The page list of the editor: creating, changing, copying, ordering and deleting pages.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the editor's page endpoints, one short action per route.
final readonly class PagesApiController
{
    /** The editor API's checks, authentication, the page records, the router, preview links, SEO URLs and the languages. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private PageRepository $pages,
        private FileRouter $router,
        private Preview $preview,
        private Seo $seo,
        private LapisConfig $config,
        private LocaleContext $locales,
    ) {}

    /** Every page: the records and the page files without one, as a tree by path (or trashed pages with ?trash=1, outdated translations only with ?stale=1). */
    #[Get('/_lapis/api/pages')]
    public function listPages(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $locFilter = $this->localeFilter($request);

        if (false === $locFilter) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $isTrash = EditorApi::flag($request, 'trash');

        if ($isTrash) {
            return $this->trashResponse($locFilter);
        }

        $query = trim(EditorApi::string($request, 'q'));
        $rawStatus = trim(EditorApi::string($request, 'status'));
        $statusFilter = in_array($rawStatus, ['published', 'draft'], strict: true) ? $rawStatus : null;
        $onlyStale = EditorApi::flag($request, 'stale');
        $groups = $this->config->isMultilingual() ? $this->groupStatuses() : [];
        $staleness = $this->pages->staleness();
        $byPath = '' === $query
            ? $this->allPagesByPath($locFilter, $statusFilter, $groups, $staleness)
            : $this->searchPagesByPath($locFilter, $query, $statusFilter, $groups, $staleness);

        if ($onlyStale) {
            $byPath = array_filter(
                $byPath,
                /** @param array<string, mixed> $row */
                static fn (array $row): bool => true === ($row['stale'] ?? false),
            );
        }
        ksort($byPath);

        return new Json([
            'items' => array_values($byPath),
            'routes' => array_map(
                /** @return array{pattern: string, static: bool, types: list<string>} */
                static fn (FileRoute $r): array => ['pattern' => $r->pattern(), 'static' => $r->isStatic(), 'types' => array_keys($r->variants)],
                $this->router->routes(),
            ),
            'types' => $this->router->pageTypes(),
            'trashCount' => $this->pages->trashedCount('all'),
        ]);
    }

    /**
     * All active pages and virtual static routes keyed by locale and path.
     *
     * @param array<string, array<string, string>> $groups
     * @param array<int, array{stale: bool, sourceUpdatedAt: ?string}> $staleness
     *
     * @return array<string, array<string, mixed>>
     */
    private function allPagesByPath(string $locFilter, ?string $statusFilter, array $groups, array $staleness): array
    {
        $byPath = [];

        foreach ($this->pages->query(includeDrafts: true, order: 'path', locale: $locFilter) as $page) {
            $stale = $staleness[$page->id ?? 0] ?? ['stale' => false, 'sourceUpdatedAt' => null];
            $row = $page->jsonSerialize();
            $row['exists'] = true;
            $row['stale'] = $stale['stale'];
            $row['source_updated_at'] = $stale['sourceUpdatedAt'];
            $row['translations'] = (object) (null === $page->translationGroup ? [] : $groups[$page->translationGroup] ?? []);
            $byPath["{$page->locale}\0{$page->path}"] = $row;
        }

        $this->addVirtualStaticRoutes($byPath, $locFilter);

        if (null !== $statusFilter) {
            return array_filter(
                $byPath,
                /** @param array<string, mixed> $row */
                static fn (array $row): bool => ($row['status'] ?? null) === $statusFilter,
            );
        }

        return $byPath;
    }

    /**
     * Matching active pages and virtual static routes keyed by locale and path, each with its match snippet.
     *
     * @param array<string, array<string, string>> $groups
     * @param array<int, array{stale: bool, sourceUpdatedAt: ?string}> $staleness
     *
     * @return array<string, array<string, mixed>>
     */
    private function searchPagesByPath(string $locFilter, string $query, ?string $statusFilter, array $groups, array $staleness): array
    {
        $storedKeys = [];

        foreach ($this->pages->query(includeDrafts: true, order: 'path', locale: $locFilter) as $stored) {
            $storedKeys["{$stored->locale}\0{$stored->path}"] = true;
        }

        $byPath = [];

        foreach ($this->pages->search($query, locale: $locFilter, status: $statusFilter) as $hit) {
            $page = $hit['page'];
            $stale = $staleness[$page->id ?? 0] ?? ['stale' => false, 'sourceUpdatedAt' => null];
            $row = $page->jsonSerialize();
            $row['exists'] = true;
            $row['stale'] = $stale['stale'];
            $row['source_updated_at'] = $stale['sourceUpdatedAt'];
            $row['translations'] = (object) (null === $page->translationGroup ? [] : $groups[$page->translationGroup] ?? []);
            $row['match'] = $hit['match'];
            $byPath["{$page->locale}\0{$page->path}"] = $row;
        }

        $this->searchVirtualStaticRoutes($byPath, $storedKeys, $locFilter, $query, $statusFilter);

        return $byPath;
    }

    /**
     * Marks matching stored static pages and adds virtual static routes that match the search query.
     *
     * @param array<string, array<string, mixed>> $byPath
     * @param array<string, true> $storedKeys
     */
    private function searchVirtualStaticRoutes(array &$byPath, array $storedKeys, string $locFilter, string $query, ?string $statusFilter): void
    {
        $virtualLocales = 'all' === $locFilter ? array_keys($this->config->activeLocales()) : [$locFilter];
        /** @var list<array{key: string, page: Page, endpoint: bool}> $candidates */
        $candidates = [];

        foreach ($this->router->routes() as $route) {
            if (! $route->isStatic()) {
                continue;
            }

            $path = ltrim($route->pattern(), characters: '/');
            $routeFile = RouteFile::is($route->file);
            $endpoint = $routeFile || 1 === preg_match('/\.[a-z0-9]+$/i', $path);

            foreach ($virtualLocales as $loc) {
                $key = "{$loc}\0{$path}";

                if (array_key_exists($key, $byPath)) {
                    $byPath[$key]['static'] = true;
                    $byPath[$key]['endpoint'] = $endpoint;

                    continue;
                }

                if (array_key_exists($key, $storedKeys) || null !== $statusFilter && 'published' !== $statusFilter) {
                    continue;
                }

                $title = '' === $path ? translate('lapis.common.home') : ucfirst(basename($path));
                $candidates[] = ['key' => $key, 'page' => Page::virtual($path, $title, $loc), 'endpoint' => $endpoint];
            }
        }

        if ([] === $candidates) {
            return;
        }

        $scopes = array_map(
            /** @param array{key: string, page: Page, endpoint: bool} $candidate */
            static fn (array $candidate): string => $candidate['page']->scope(),
            $candidates,
        );
        $blocksByScope = $this->pages->blocksForScopes($scopes);

        foreach ($candidates as $candidate) {
            $virtual = $candidate['page'];
            $match = PageRepository::matchPage($virtual, $blocksByScope[$virtual->scope()] ?? [], $query);

            if (null === $match) {
                continue;
            }

            $row = $virtual->jsonSerialize();
            $row['exists'] = false;
            $row['static'] = true;
            $row['endpoint'] = $candidate['endpoint'];
            $row['match'] = $match;
            $byPath[$candidate['key']] = $row;
        }
    }

    /**
     * Adds static file routes that have no stored page record yet.
     *
     * @param array<string, array<string, mixed>> $byPath
     */
    private function addVirtualStaticRoutes(array &$byPath, string $locFilter): void
    {
        $virtualLocales = 'all' === $locFilter ? array_keys($this->config->activeLocales()) : [$locFilter];

        foreach ($this->router->routes() as $route) {
            if (! $route->isStatic()) {
                continue;
            }

            $path = ltrim($route->pattern(), characters: '/');
            // Feeds, JSON and other route files are not pages to edit; the editor lists them apart.
            $routeFile = RouteFile::is($route->file);
            $fileName = 1 === preg_match('/\.[a-z0-9]+$/i', $path);

            foreach ($virtualLocales as $loc) {
                $key = "{$loc}\0{$path}";

                if (! array_key_exists($key, $byPath)) {
                    $byPath[$key] = Page::virtual($path, '' === $path ? translate('lapis.common.home') : ucfirst(basename($path)), $loc)->jsonSerialize();
                    $byPath[$key]['exists'] = false;
                }

                $byPath[$key]['static'] = true;
                $byPath[$key]['endpoint'] = $routeFile || $fileName;
            }
        }
    }

    /** Pages currently in the trash. */
    #[Get('/_lapis/api/pages/trash')]
    public function listTrash(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $locFilter = $this->localeFilter($request, defaultAll: true);

        if (false === $locFilter) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        return $this->trashResponse($locFilter);
    }

    /** Creates a page record (a draft). */
    #[Post('/_lapis/api/pages')]
    public function createPage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $title = trim(EditorApi::string($request, 'title'));
        $type = EditorApi::string($request, 'type', 'page');
        $path = EditorApi::string($request, 'path');
        $path = PageRepository::normalizePath('' === $path ? PageRepository::slugify($title) : $path);

        if ('' === $title) {
            return EditorApi::error(translate('lapis.http.give_page_title'));
        }

        $locale = EditorApi::string($request, 'locale', $this->config->locale);

        if (! $this->config->hasLocale($locale)) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $copyFrom = EditorApi::int($request, 'copy_from');
        $sourceId = EditorApi::int($request, 'source_page_id');
        $source = null;

        if ($copyFrom > 0 || $sourceId > 0) {
            $source = $this->pages->find($copyFrom > 0 ? $copyFrom : $sourceId);

            if (null === $source) {
                return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
            }
        }

        $error = $this->validatePath($path, null === $source ? $type : $source->type, null, $locale);

        if (null !== $error) {
            return EditorApi::error($error);
        }

        try {
            $group = EditorApi::string($request, 'translation_group');
            $page = null === $source
                ? $this->pages->create(
                    $path,
                    $title,
                    $type,
                    status: 'draft',
                    description: EditorApi::string($request, 'description'),
                    locale: $locale,
                    translationGroup: '' === $group ? null : $group,
                )
                : $this->pages->duplicateToLocale($source, $locale, path: $path, title: $title, copyBlocks: $copyFrom > 0);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'page' => $page]);
    }

    /**
     * Updates a page's title, path, status, meta and schedule.
     *
     * @throws InvalidArgumentException never: locale is validated before ensure()
     */
    #[Post('/_lapis/api/page')]
    // @mago-expect lint:halstead each editable field of a page is checked where it is read from the request.
    public function updatePage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $id = EditorApi::int($request, 'id');
        $page = null;

        if (0 === $id) {
            $rawPath = PageRepository::normalizePath(EditorApi::string($request, 'path'));

            if (self::isReservedPath($rawPath)) {
                return EditorApi::error(translate('lapis.http.path_reserved'));
            }

            $loc = EditorApi::string($request, 'locale', $this->locales->current());

            if (! $this->config->hasLocale($loc)) {
                return EditorApi::error(translate('lapis.http.invalid_page'));
            }

            $page = $this->pages->ensure($rawPath, locale: $loc);
        }

        $page ??= $this->pages->find($id);

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        $input = EditorApi::array($request, 'changes');
        $changes = [];

        foreach (['title', 'path', 'type', 'description', 'status'] as $field) {
            /** @var mixed $value */
            $value = $input[$field] ?? null;

            if (is_scalar($value)) {
                $changes[$field] = (string) $value;
            }
        }

        /** @var mixed $sort */
        $sort = $input['sort'] ?? null;

        if (is_numeric($sort)) {
            $changes['sort'] = (int) $sort;
        }

        if (array_key_exists('status', $changes) && ! in_array($changes['status'], ['draft', 'published'], strict: true)) {
            return EditorApi::error(translate('lapis.http.invalid_status'));
        }

        if (array_key_exists('path', $changes) || array_key_exists('type', $changes)) {
            $path = PageRepository::normalizePath($changes['path'] ?? $page->path);
            $type = $changes['type'] ?? $page->type;

            $error = $this->validatePath($path, $type, $page, $page->locale);

            if (null !== $error) {
                return EditorApi::error($error);
            }
        }

        /** @var mixed $meta */
        $meta = $input['meta'] ?? null;

        if (is_array($meta)) {
            // Merge with the stored meta; null or '' removes a key.
            $changes['meta'] = array_filter(
                Seo::cleanMeta([...$page->meta, ...$meta]),
                static fn (mixed $value): bool => null !== $value && '' !== $value,
            );
        }

        try {
            $page = $this->pages->update($page, $changes);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'page' => $page]);
    }

    /** Copies a page with its blocks, as a draft. */
    #[Post('/_lapis/api/page/duplicate')]
    public function duplicatePage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $page = $this->pages->find(EditorApi::int($request, 'id'));

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        $path = EditorApi::string($request, 'path');
        $locale = EditorApi::string($request, 'locale');
        $targetLocale = '' === $locale ? null : $locale;

        if (null !== $targetLocale && ! $this->config->hasLocale($targetLocale)) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        try {
            $copy = $this->pages->duplicate($page, '' === $path ? null : $path, targetLocale: $targetLocale);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        // A static file page has no template for another path.
        $error = $this->validatePath($copy->path, $copy->type, $copy, $copy->locale);

        if (null !== $error) {
            $this->pages->delete($copy);

            return EditorApi::error($error);
        }

        return new Json(['ok' => true, 'page' => $copy]);
    }

    /** A signed link that shows the page with its drafts to someone without an account. */
    #[Post('/_lapis/api/preview-link')]
    public function previewLink(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $hours = max(1, min(EditorApi::int($request, 'hours', 72), 24 * 30));
        $path = PageRepository::normalizePath(EditorApi::string($request, 'path'));
        $link = $this->preview->link($path, $hours);

        return new Json(['ok' => true, 'url' => $this->seo->absolute($link), 'expires' => now()->getTimestamp()->getSeconds() + ($hours * 3600)]);
    }

    /** Saves the order of the pages. */
    #[Post('/_lapis/api/pages/reorder')]
    public function reorderPages(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $ids = array_values(array_filter(EditorApi::array($request, 'ids'), is_int(...)));
        $this->pages->reorder($ids);

        return new Json(['ok' => true]);
    }

    /** Moves a page to the trash (or permanently deletes it when ?permanent=1). */
    #[Post('/_lapis/api/page/delete')]
    #[Delete('/_lapis/api/page/delete')]
    #[Delete('/_lapis/api/pages')]
    public function deletePage(Request $request): Response
    {
        return $this->handleDelete($request);
    }

    /** Moves a page identified by URL parameter (id or path) to the trash (or purges with ?permanent=1). */
    #[Delete('/_lapis/api/pages/{id:.+}')]
    public function deletePageById(Request $request, string $id): Response
    {
        return $this->handleDelete($request, $id);
    }

    /** Restores a trashed page. */
    #[Post('/_lapis/api/pages/restore')]
    #[Post('/_lapis/api/page/restore')]
    public function restorePage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $page = $this->resolveTrashedTarget($request);

        if (false === $page) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $restored = $this->pages->restore($page);
        } catch (PagePathConflict $exception) {
            return EditorApi::error($exception->getMessage(), Status::CONFLICT);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'page' => $restored]);
    }

    /** Permanently deletes a trashed page and its content. */
    #[Post('/_lapis/api/pages/purge')]
    #[Post('/_lapis/api/page/purge')]
    #[Delete('/_lapis/api/pages/purge')]
    public function purgePage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $page = $this->resolveTrashedTarget($request);

        if (false === $page) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $this->pages->purge($page);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true]);
    }

    /** Shared soft-delete / permanent-delete handler for page delete routes. */
    private function handleDelete(Request $request, string $routeRef = ''): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $permanent = EditorApi::flag($request, 'permanent');

        if ($permanent) {
            $page = $this->resolveTrashedTarget($request, $routeRef);

            if (null === $page) {
                $page = $this->resolveActiveTarget($request, $routeRef);
            }

            if (false === $page) {
                return EditorApi::error(translate('lapis.http.invalid_page'));
            }

            if (null === $page) {
                return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
            }

            try {
                $page->isTrashed() ? $this->pages->purge($page) : $this->pages->delete($page);
            } catch (InvalidArgumentException $exception) {
                return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
            }

            return new Json(['ok' => true]);
        }

        $page = $this->resolveActiveTarget($request, $routeRef);

        if (false === $page) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $trashed = $this->pages->trash($page, deletedBy: $this->auth->id());
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage(), Status::NOT_FOUND);
        }

        return new Json(['ok' => true, 'page' => $trashed]);
    }

    /** Trashed pages response payload with deletion timestamp and actor name. */
    private function trashResponse(string $locFilter): Response
    {
        $names = [];

        foreach ($this->auth->users() as $user) {
            $names[$user['id']] = '' === $user['name'] ? $user['email'] : $user['name'];
        }

        $items = [];

        foreach ($this->pages->trashed($locFilter) as $page) {
            $row = $page->jsonSerialize();
            $row['deleted_at'] = $page->deletedAt;
            $row['deleted_by'] = $page->deletedBy;
            $row['deletedByName'] = null === $page->deletedBy ? null : $names[$page->deletedBy] ?? null;
            $items[] = $row;
        }

        return new Json(['items' => $items]);
    }

    /** Resolves an active page by id or path+locale from the request/route; false for an invalid locale. */
    private function resolveActiveTarget(Request $request, string $routeRef = ''): Page|false|null
    {
        return $this->resolveTarget($request, $routeRef, trashed: false);
    }

    /** Resolves a trashed page by id or path+locale from the request/route; false for an invalid locale. */
    private function resolveTrashedTarget(Request $request, string $routeRef = ''): Page|false|null
    {
        return $this->resolveTarget($request, $routeRef, trashed: true);
    }

    /**
     * Resolves an active or trashed page by id (route or body/query) or by path+locale.
     */
    // @mago-expect lint:no-boolean-flag-parameter shared lookup for active vs trashed pages.
    private function resolveTarget(Request $request, string $routeRef, bool $trashed): Page|false|null
    {
        $numericRoute = '' !== $routeRef && 1 === preg_match('/^\d+$/', $routeRef);
        $id = $numericRoute ? (int) $routeRef : EditorApi::int($request, 'id');

        if ($id > 0) {
            return $trashed ? $this->pages->findTrashed($id) : $this->pages->find($id);
        }

        /** @var mixed $rawPath */
        $rawPath = '' === $routeRef ? EditorApi::input($request, 'path') : $routeRef;

        if (! is_string($rawPath)) {
            return null;
        }

        $locale = EditorApi::string($request, 'locale', $this->locales->current());

        if (! $this->config->hasLocale($locale)) {
            return false;
        }

        $normalized = PageRepository::normalizePath($rawPath);

        return $trashed ? $this->pages->findTrashedByPath($normalized, $locale) : $this->pages->findByPath($normalized, $locale);
    }

    /** Makes two pages translations of each other. */
    #[Post('/_lapis/api/page/link')]
    public function linkPages(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $first = $this->pages->find(EditorApi::int($request, 'page_id'));
        $second = $this->pages->find(EditorApi::int($request, 'target_id'));

        if (null === $first || null === $second) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $this->pages->linkTranslations($first, $second);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'translations' => (object) $this->translationMap($first)]);
    }

    /** Takes a page (target_id, else page_id) out of its translation group. */
    #[Post('/_lapis/api/page/unlink')]
    public function unlinkPage(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $page = $this->pages->find(EditorApi::int($request, 'page_id'));
        $targetId = EditorApi::int($request, 'target_id');
        $target = $targetId > 0 ? $this->pages->find($targetId) : $page;

        if (null === $page || null === $target) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        try {
            $this->pages->unlinkTranslation($target);
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        return new Json(['ok' => true, 'translations' => (object) $this->translationMap($page)]);
    }

    /**
     * The stored translations of a page (fresh from the database), by language.
     *
     * @return array<string, array{id: ?int, title: string, path: string, url: string, status: string}>
     */
    private function translationMap(Page $page): array
    {
        $fresh = null === $page->id ? null : $this->pages->find($page->id);
        $map = [];

        foreach (null === $fresh ? [] : $this->pages->translations($fresh) as $loc => $translation) {
            $map[$loc] = ['id' => $translation->id, 'title' => $translation->title, 'path' => $translation->path, 'url' => $translation->url(), 'status' => $translation->status];
        }

        return $map;
    }

    /** The `locale` query: the current language (or 'all' when $defaultAll), 'all', or a configured one; false for an unknown one. */
    // @mago-expect lint:no-boolean-flag-parameter trash listing defaults to 'all' locales when none is queried.
    private function localeFilter(Request $request, bool $defaultAll = false): string|false
    {
        /** @var mixed $loc */
        $loc = $request->query['locale'] ?? null;

        if (! is_string($loc) || '' === $loc) {
            return $defaultAll ? 'all' : $this->locales->current();
        }

        return 'all' === $loc || $this->config->hasLocale($loc) ? $loc : false;
    }

    /**
     * Statuses of every stored page by translation group: group => language => status.
     *
     * @return array<string, array<string, string>>
     */
    private function groupStatuses(): array
    {
        $groups = [];

        foreach ($this->pages->query(includeDrafts: true, locale: 'all') as $page) {
            if (null === $page->translationGroup) {
                continue;
            }

            $groups[$page->translationGroup][$page->locale] = $page->status;
        }

        return $groups;
    }

    /** Why a path cannot be a page's (reserved, invalid type, taken), null if it can. */
    private function validatePath(string $path, string $type, ?Page $current = null, ?string $locale = null): ?string
    {
        if (self::isReservedPath($path)) {
            return translate('lapis.http.path_reserved');
        }

        $validType = 1 === preg_match('/^[a-z0-9][a-z0-9_-]*$/', $type);

        if (! $validType) {
            return translate('lapis.http.no_template_path_path_create', path: $path, type: $type);
        }

        $existing = $this->pages->findByPath($path, $locale);

        if (null !== $existing && $existing->id !== $current?->id) {
            return translate('lapis.http.page_already_exists_at_path', path: $path);
        }

        $noTemplate = $this->router->templateFor($path, $type) === null;

        if ($noTemplate) {
            return translate('lapis.http.no_template_path_path_create', path: $path, type: $type);
        }

        return null;
    }

    /**
     * Whether a normalized path falls under Lapis's own prefixes.
     *
     * @pure
     */
    private static function isReservedPath(string $path): bool
    {
        return 1 === preg_match('#(^|/)(_lapis|assets|uploads)(/|$)#', $path);
    }
}
