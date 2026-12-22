<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Auth\Role;
use Lapis\Content\BlockDiff;
use Lapis\Content\BlockKind;
use Lapis\Content\BlockRepository;
use Lapis\Content\BlockTypes;
use Lapis\Content\BlockWasChanged;
use Lapis\Content\BuiltInBlock;
use Lapis\Content\PageRepository;
use Lapis\Content\PluginBlock;
use Lapis\Content\ScheduledPublishing;
use Lapis\LapisConfig;
use Lapis\View\Cms;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_filter;
use function array_map;
use function array_pad;
use function array_unique;
use function array_values;
use function explode;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function str_starts_with;
use function strpos;
use function substr;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;
use function trim;

/**
 * Drafts of blocks: saving, publishing, discarding, history, scheduled publishing.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the editor's block endpoints, one short action per route.
final readonly class BlocksApiController
{
    /** The editor API's checks and the services the block endpoints use. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private BlockRepository $blocks,
        private PageRepository $pages,
        private Cms $cms,
        private BlockTypes $blockTypes,
        private ScheduledPublishing $schedules,
        private LapisConfig $config,
    ) {}

    /**
     * Saves a block's draft, cleaned for its type. With expected_version (the
     * version the editor loaded) a block someone else saved since is not
     * overwritten: 409 with what is stored now. force: true saves over it.
     *
     * @throws InvalidArgumentException never: validScope() checks the language of a path scope
     */
    #[Post('/_lapis/api/block')]
    public function saveBlock(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $name = EditorApi::string($request, 'name');
        $kind = $this->blockTypes->get(EditorApi::string($request, 'type', 'text'));
        $scope = EditorApi::string($request, 'scope');

        if ('' === $name || null === $kind || ! $this->validScope($scope)) {
            return EditorApi::error(translate('lapis.http.invalid_block'));
        }

        // First edit on a static file page: create its record.
        if (str_starts_with($scope, 'path:')) {
            [$locale, $path] = $this->pathScope($scope);
            $scope = $this->pages->ensure($path, locale: $locale)->scope();
        }

        /** @var mixed $value */
        $value = $kind->clean(EditorApi::input($request, 'value'));

        try {
            $version = $this->persistDraft($request, $scope, $name, $kind->name(), $value);
        } catch (BlockWasChanged $changed) {
            return self::conflict($changed, $kind, $scope);
        }

        // Plugin block types are rendered on the server; the editor swaps the HTML in.
        $html = $kind instanceof PluginBlock && null !== $value ? $kind->html($value, []) : null;

        // An image picked for a place gets that place's variant right away.
        $image = null;
        /** @var mixed $src */
        $src = BuiltInBlock::Image === $kind && is_array($value) ? $value['src'] ?? '' : '';

        if (is_string($src) && '' !== $src) {
            [$size, $fit] = array_pad(explode(' ', trim(EditorApi::string($request, 'size'))), length: 2, value: null);
            $image = $this->cms->imageVariant($src, $size, $fit, $value['rotate'] ?? 0, $value['crop'] ?? null);
        }

        return new Json(array_filter(
            ['ok' => true, 'scope' => $scope, 'version' => $version, 'pending' => $this->blocks->pendingCount(), 'html' => $html, 'image' => $image],
            static fn (mixed $v): bool => null !== $v,
        ));
    }

    /** 409: what is stored now (cleaned for the block's type), who saved it and when, for the editor's conflict dialog. */
    private static function conflict(BlockWasChanged $changed, BlockKind $kind, string $scope): Response
    {
        return EditorApi::error(translate('lapis.http.block_changed_meanwhile'), Status::CONFLICT, [
            'conflict' => true,
            'scope' => $scope,
            'current_value' => null === $changed->value ? null : $kind->clean($changed->value),
            'current_version' => $changed->version,
            'updated_by' => $changed->updatedBy,
            'updated_at' => $changed->updatedAt,
        ]);
    }

    /** Publishes the drafts of some pages (or all). */
    #[Post('/_lapis/api/publish')]
    public function publish(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $role = $this->auth->role();

        if ($this->config->requireApproval && Role::Admin !== $role) {
            return EditorApi::error(translate('lapis.http.approval_required'), Status::FORBIDDEN);
        }

        $scopes = $this->scopes($request);

        if (false === $scopes) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $count = $this->blocks->publish($scopes, userId: $this->auth->id());

        return new Json(['ok' => true, 'published' => $count, 'pending' => $this->blocks->pendingCount()]);
    }

    /** Discards the drafts of some pages (or all). */
    #[Post('/_lapis/api/discard')]
    public function discard(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $scopes = $this->scopes($request);

        if (false === $scopes) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $count = $this->blocks->discard($scopes, userId: $this->auth->id());

        return new Json(['ok' => true, 'discarded' => $count, 'pending' => $this->blocks->pendingCount()]);
    }

    /** The unpublished drafts, with the pages they are on. */
    #[Get('/_lapis/api/pending')]
    public function pending(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $pending = $this->blocks->pendingWithValues();
        $pageIds = array_unique(array_filter(array_map(
            /** @param array{scope: string, ...} $b */
            static fn (array $b): ?int => str_starts_with($b['scope'], 'page:') ? (int) substr($b['scope'], offset: 5) : null,
            $pending,
        )));
        $titles = [];

        foreach ($pageIds as $id) {
            $page = $this->pages->find($id);
            $titles["page:{$id}"] = $page ? ['title' => $page->title, 'url' => $page->url()] : null;
        }

        $items = [];

        foreach ($pending as $item) {
            $isGlobal = BlockRepository::GLOBAL === $item['scope'] || str_starts_with($item['scope'], 'global:');
            $locale = BlockRepository::GLOBAL === $item['scope'] ? $this->config->locale : substr($item['scope'], offset: 7);
            $items[] = [
                'scope' => $item['scope'],
                'name' => $item['name'],
                'type' => $item['type'],
                'updated_at' => $item['updated_at'],
                'page' => $isGlobal ? ['title' => translate('lapis.http.global'), 'url' => null, 'locale' => $locale] : $titles[$item['scope']] ?? null,
                'diff' => BlockDiff::compare($item['type'], $item['value'], $item['draft']),
            ];
        }

        return new Json(['schedules' => (object) $this->schedules->all(), 'items' => $items]);
    }

    /** A block's earlier published values. */
    #[Get('/_lapis/api/revisions')]
    public function revisions(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        $kind = $this->blockTypes->get(EditorApi::string($request, 'type', 'text'));

        if (null === $kind) {
            return EditorApi::error(translate('lapis.http.invalid_block'));
        }

        // Cleaned for the block's type: the editor puts the value into the page.
        $cleaned = [];

        foreach ($this->blocks->revisions(EditorApi::string($request, 'scope'), EditorApi::string($request, 'name')) as $revision) {
            $revision['value'] = $kind->clean($revision['value']);
            $cleaned[] = $revision;
        }

        /** @var mixed $currentValue */
        $currentValue = $cleaned[0]['value'] ?? null;
        $items = [];

        foreach ($cleaned as $i => $revision) {
            /** @var mixed $previousValue */
            $previousValue = $cleaned[$i + 1]['value'] ?? null;
            $revision['diff'] = BlockDiff::compare($kind->name(), $previousValue, $revision['value']);
            $revision['restore_diff'] = 0 === $i ? null : BlockDiff::compare($kind->name(), $currentValue, $revision['value']);
            $items[] = $revision;
        }

        return new Json(['items' => $items]);
    }

    /**
     * Unpublishes a page at a given time (action = unpublish), or cancels with at = null.
     *
     * @throws InvalidArgumentException never: the page is stored
     */
    private function scheduleUnpublish(string $scope, mixed $at): Response
    {
        $id = str_starts_with($scope, 'page:') ? (int) substr($scope, offset: 5) : 0;
        $page = $this->pages->find($id);

        if (null === $page) {
            return EditorApi::error(translate('lapis.http.page_not_found'), Status::NOT_FOUND);
        }

        $now = now()->getTimestamp()->getSeconds();

        if (null !== $at && (! is_int($at) || $at <= $now)) {
            return EditorApi::error(translate('lapis.http.choose_time_in_future'));
        }

        $page = $this->schedules->scheduleUnpublish($page, $at);

        return new Json(['ok' => true, 'page' => $page]);
    }

    /**
     * Publish a page's drafts at a given time (unix seconds), or cancel with at = null; action = unpublish: hide the page then.
     *
     * @throws InvalidArgumentException never: the page is stored
     */
    #[Post('/_lapis/api/schedule')]
    public function schedule(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $role = $this->auth->role();

        if ($this->config->requireApproval && Role::Admin !== $role) {
            return EditorApi::error(translate('lapis.http.approval_required'), Status::FORBIDDEN);
        }

        $scope = EditorApi::string($request, 'scope');
        /** @var mixed $at */
        $at = EditorApi::input($request, 'at');

        if (! $this->validScope($scope) || str_starts_with($scope, 'path:')) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $unpublish = 'unpublish' === EditorApi::string($request, 'action');

        if ($unpublish) {
            return $this->scheduleUnpublish($scope, $at);
        }

        if (null === $at) {
            $this->schedules->cancel($scope);

            return new Json(['ok' => true, 'schedules' => (object) $this->schedules->all()]);
        }

        $past = ! is_int($at) || $at <= now()->getTimestamp()->getSeconds();

        if ($past) {
            return EditorApi::error(translate('lapis.http.choose_time_in_future'));
        }

        $this->schedules->schedule($scope, $at, $this->auth->id());

        return new Json(['ok' => true, 'schedules' => (object) $this->schedules->all()]);
    }

    /**
     * Optional "scopes" of publish/discard: null = everything.
     *
     * @return list<string>|null|false false when invalid
     */
    private function scopes(Request $request): array|false|null
    {
        /** @var mixed $scopes */
        $scopes = EditorApi::input($request, 'scopes');

        if (null === $scopes) {
            return null;
        }

        if (! is_array($scopes) || [] === $scopes) {
            return false;
        }

        $valid = [];

        /** @var mixed $scope */
        foreach ($scopes as $scope) {
            if (! is_string($scope) || ! $this->validScope($scope) || str_starts_with($scope, 'path:')) {
                return false;
            }

            $valid[] = $scope;
        }

        return array_values(array_unique($valid));
    }

    /**
     * A `path:` scope's language and path: `path:{path}` is the site's language, `path:{locale}:{path}` another one.
     *
     * @return array{0: string, 1: string}
     */
    private function pathScope(string $scope): array
    {
        $rest = substr($scope, offset: 5);
        $colon = strpos($rest, needle: ':');
        $locale = false === $colon ? '' : substr($rest, offset: 0, length: $colon);

        if (false !== $colon && $this->config->hasLocale($locale)) {
            return [$locale, substr($rest, offset: $colon + 1)];
        }

        return [$this->config->locale, $rest];
    }

    /**
     * Whether a scope names the global blocks (of a language), a page record or a page path (in a language).
     *
     * @mutation-free
     */
    private function validScope(string $scope): bool
    {
        if (str_starts_with($scope, 'path:')) {
            $path = $this->pathScope($scope)[1];

            return 1 === preg_match('#^[a-z0-9/_-]*$#', $path) && 1 !== preg_match('#(^|/)(_lapis|assets|uploads)(/|$)#', $path);
        }

        $global = BlockRepository::GLOBAL === $scope || str_starts_with($scope, 'global:') && $this->config->hasLocale(substr($scope, offset: 7));

        return $global || 1 === preg_match('/^page:\d+$/', $scope);
    }

    /**
     * Persists a draft, checking expected_version unless omitted or forced.
     *
     * @throws BlockWasChanged
     */
    private function persistDraft(Request $request, string $scope, string $name, string $type, mixed $value): int
    {
        $force = EditorApi::flag($request, 'force');
        $sent = null !== EditorApi::input($request, 'expected_version');

        return $sent && ! $force
            ? $this->blocks->saveDraftIfVersion($scope, $name, $type, $value, EditorApi::int($request, 'expected_version'), $this->auth->id())
            : $this->blocks->saveDraft($scope, $name, $type, $value, $this->auth->id());
    }
}
