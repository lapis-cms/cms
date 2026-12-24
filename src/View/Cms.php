<?php

declare(strict_types=1);

namespace Lapis\View;

use InvalidArgumentException;
use Lapis\Assets\AssetMapper;
use Lapis\Assets\ImportMap;
use Lapis\Auth\Auth;
use Lapis\Content\BlockKind;
use Lapis\Content\BlockRepository;
use Lapis\Content\BlockTypes;
use Lapis\Content\BuiltInBlock;
use Lapis\Content\Page;
use Lapis\Content\PageRepository;
use Lapis\Content\Preview;
use Lapis\Data\DataRegistry;
use Lapis\Data\Records;
use Lapis\Database\Db;
use Lapis\Http\CspNonce;
use Lapis\Http\PageCacheRules;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Lapis\Media\ImageSize;
use Lapis\Media\Placement;
use Lapis\Media\Variants;
use Lapis\Routing\FileRouter;
use Lapis\Sections\SectionRegistry;
use Lapis\Seo\Feed;
use Lapis\Seo\Seo;
use Lapis\Settings\Settings;
use Lapis\Support\Value;
use Lapis\Validation\ValueType;
use Tempest\Container\Singleton;
use Tempest\Http\Request;
use Tempest\Support\Html\HtmlString;
use Tempest\Support\Paginator\PaginatedData;
use Tempest\Support\Paginator\Paginator;
use Throwable;

use function array_filter;
use function array_keys;
use function array_pop;
use function array_slice;
use function array_values;
use function count;
use function end;
use function http_build_query;
use function in_array;
use function is_array;
use function is_iterable;
use function is_numeric;
use function is_scalar;
use function is_string;
use function ltrim;
use function max;
use function parse_url;
use function str_contains;
use function str_starts_with;
use function Tempest\Container\get;
use function trim;

use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * The per-request view helper, available as `$cms` in pages and components
 * (or via `Lapis\cms()`).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods the $cms helper of templates: its public API is this list of small methods.
final class Cms
{
    /** The page being rendered, null outside a page. */
    public ?Page $page = null;

    /** @var array<string, string> */
    public array $params = [];

    /** The services behind the helper. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private readonly Auth $auth,
        private readonly BlockRepository $blocks,
        private readonly PageRepository $pageRepository,
        private readonly Settings $settings,
        private readonly AssetMapper $assets,
        private readonly ImportMap $importMap,
        public readonly LapisConfig $config,
        private readonly BlockTypes $blockTypes,
        private readonly LocaleContext $locales,
        private readonly CspNonce $cspNonce,
    ) {}

    /** Signed in and edit mode switched on: blocks get editor attributes. */
    public function isEditing(): bool
    {
        return $this->auth->editMode() && ! get(Preview::class)->editorSuppressed();
    }

    /** Signed in (drafts are visible). */
    public function isEditor(): bool
    {
        return $this->auth->check();
    }

    /** @var list<array{0: RepeatView|SectionsView, 1: string}> the repeat items and sections being rendered, innermost last */
    private array $items = [];

    /**
     * @internal Used by <x-repeat>.
     *
     * @param iterable<array-key, mixed> $attributes
     */
    public function repeatView(string $name, bool $global, iterable $attributes): RepeatView
    {
        $attrs = Value::named($attributes);

        [$scope, $name] = $this->placement($name, $global);

        $defaults = [];
        /** @var mixed $items */
        $items = $attrs['items'] ?? null;
        $i = 0;

        /** @var mixed $item */
        foreach (is_iterable($items) ? $items : [] as $item) {
            $defaults['d' . $i++] = is_array($item) ? Value::named($item) : ['title' => is_scalar($item) ? (string) $item : ''];
        }

        /** @var mixed $stored */
        $stored = $this->blockValue($scope, $name);

        return new RepeatView(
            name: $name,
            scope: $scope,
            ids: is_array($stored) ? array_values(array_filter($stored, is_string(...))) : array_keys($defaults),
            defaults: $defaults,
            editing: $this->isEditing(),
            hasDraft: $this->isEditor() && $this->blocks->hasDraft($scope, $name),
            attributes: $attrs,
        );
    }

    /**
     * @internal Used by <x-sections>: the list with every section rendered in it.
     *
     * @param iterable<array-key, mixed> $attributes
     */
    public function sections(string $name, bool $global, iterable $attributes): string
    {
        $view = $this->sectionsView($name, $global, Value::named($attributes));
        $html = $view->open();

        foreach ($view->items as ['id' => $id, 'type' => $type]) {
            $shown = in_array($type, $view->allowed, strict: true);
            $html .= $view->item($id, $type, $shown ? $this->section($view, $id, $type) : null);
        }

        foreach ($view->sections as $type => $section) {
            $html .= $view->template($section, $this->section($view, SectionsView::TEMPLATE_ID, $type));
        }

        return $html . $view->close();
    }

    /**
     * The view of an <x-sections> list: its sections (stored, else the defaults), the types it allows, its limit.
     *
     * @param array<string, mixed> $attrs
     */
    private function sectionsView(string $name, bool $global, array $attrs): SectionsView
    {
        $registry = get(SectionRegistry::class);
        [$scope, $name] = $this->placement($name, $global);
        $defaults = self::defaultSections($attrs['default'] ?? null);
        $allowed = $registry->allowed($attrs['allow'] ?? null);
        $editing = $this->isEditing();

        /** @var mixed $stored */
        $stored = $this->blockValue($scope, $name);
        /** @var list<array{id: string, type: string}> $items cleaned by the sections block type */
        $items = BuiltInBlock::Sections->clean(is_array($stored) ? $stored : $defaults);
        /** @var mixed $max */
        $max = $attrs['max'] ?? null;
        $max = is_numeric($max) ? max(0, (int) $max) : null;
        $sections = [];

        foreach ($editing ? $allowed : [] as $type) {
            $sections[$type] = $registry->get($type, $this->viewData());
        }

        return new SectionsView(
            name: $name,
            scope: $scope,
            items: null === $max ? $items : array_slice($items, offset: 0, length: $max),
            defaults: $defaults,
            allowed: $allowed,
            sections: array_filter($sections),
            max: $max,
            editing: $editing,
            hasDraft: $this->isEditor() && $this->blocks->hasDraft($scope, $name),
            attributes: $attrs,
        );
    }

    /**
     * The default sections of :default, 'hero' or ['type' => 'hero', 'title' => …], by the ids d0, d1, …
     * Each one's data is what its fields show until edited, with its id and type.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function defaultSections(mixed $given): array
    {
        $defaults = [];
        $i = 0;

        /** @var mixed $item */
        foreach (is_iterable($given) ? $given : [] as $item) {
            $id = 'd' . $i++;
            $data = is_array($item) ? Value::named($item) : ['type' => Value::text($item)];
            $data['id'] = $id;
            $defaults[$id] = $data;
        }

        return $defaults;
    }

    /** One section, rendered as an item of its list: its blocks are the item's. */
    private function section(SectionsView $view, string $id, string $type): string
    {
        $this->enterItem($view, $id);

        try {
            return get(SectionRegistry::class)->render($type, $this->viewData());
        } finally {
            $this->leaveItem();
        }
    }

    /**
     * What a section's template gets, as a page file does.
     *
     * @return array<string, mixed>
     */
    private function viewData(): array
    {
        return ['page' => $this->page, 'params' => $this->params, 'site' => $this->settings, 'cms' => $this];
    }

    /**
     * Records of a data table (data/{name}.php): $cms->data('products')->where('available', true)->get().
     *
     * @throws InvalidArgumentException no such table
     */
    public function data(string $table): Records
    {
        $definition = get(DataRegistry::class)->get($table) ?? throw new InvalidArgumentException("No data table \"{$table}\" (data/{$table}.php)");

        return new Records($definition, get(Db::class));
    }

    /** Data of the repeat item (or section) being rendered: {{ $cms->item('color', '#ccc') }}. */
    public function item(string $key, mixed $default = null): mixed
    {
        if ([] === $this->items) {
            return $default;
        }

        [$repeat, $id] = end($this->items);

        return $repeat->data($id)[$key] ?? $default;
    }

    /** @internal Used by the components. */
    public function enterItem(RepeatView|SectionsView $repeat, string $id): void
    {
        $this->items[] = [$repeat, $id];
    }

    /** @internal Used by the components. */
    public function leaveItem(): void
    {
        array_pop($this->items);
    }

    /**
     * Scope and full name of a block: inside a repeat item it belongs to the
     * item ("prices.d0.title") and to the repeat's scope.
     *
     * @return array{0: string, 1: string}
     */
    // @mago-expect lint:no-boolean-flag-parameter whether the block is global: the global attribute of <x-block>, handed on.
    private function placement(string $name, bool $global): array
    {
        if ([] !== $this->items) {
            [$repeat, $id] = end($this->items);

            return [$repeat->scope, "{$repeat->name}.{$id}.{$name}"];
        }

        return [$global ? $this->locales->globalScope() : $this->page?->scope() ?? $this->locales->globalScope(), $name];
    }

    /**
     * @internal Used by the components.
     *
     * @param iterable<array-key, mixed> $attributes
     */
    public function blockView(string $name, string $type, bool $global, iterable $attributes): BlockView
    {
        $kind = $this->blockTypes->forTemplate($type);
        $attrs = Value::named($attributes);
        $isMissing = $kind->name() !== $type;

        // The value of a missing plugin's block is not plain text.
        if ($isMissing) {
            unset($attrs['default']);
        }

        $attrs = $this->withItemData($attrs, $name, $kind);
        [$scope, $name] = $this->placement($name, $global);

        // Cleaned by the type the template gives, whatever type it was saved under:
        // the view and the image variant both work from the cleaned value.
        /** @var mixed $stored */
        $stored = $this->blockValue($scope, $name);
        /** @var mixed $value */
        $value = null === $stored ? null : $kind->clean($stored);
        /** @var mixed $src */
        $src = is_array($value) && $kind->hasValue($value) ? $value['src'] ?? '' : $attrs['src'] ?? '';

        return new BlockView(
            name: $name,
            kind: $kind,
            scope: $scope,
            value: $value,
            editing: $this->isEditing(),
            hasDraft: $this->isEditor() && $this->blocks->hasDraft($scope, $name),
            attributes: $attrs,
            sources: BuiltInBlock::Image === $kind ? $this->imageSources(is_scalar($src) ? (string) $src : '', $attrs, is_array($value) ? $value : []) : null,
            version: $this->blocks->version($scope, $name),
        );
    }

    /**
     * Inside a repeat item, the item's data is the default ("title" => …), images take it as src.
     *
     * @param array<string, mixed> $attrs
     * @return array<string, mixed>
     */
    private function withItemData(array $attrs, string $name, BlockKind $kind): array
    {
        if ([] === $this->items) {
            return $attrs;
        }

        [$repeat, $id] = end($this->items);
        /** @var mixed $default */
        $default = $repeat->data($id)[$name] ?? null;

        if (is_scalar($default)) {
            $attrs += [BuiltInBlock::Image === $kind ? 'src' : 'default' => (string) $default];
        }

        return $attrs;
    }

    /**
     * Variant of the block's image for this place (see Lapis\Media\Variants).
     *
     * @param string $src the cleaned block's address, or the template's default
     * @param array<string, mixed> $attributes
     * @param array<array-key, mixed> $value the cleaned value: its rotation and crop
     * @return array{src: string, srcset: ?string, width: int, height: int}|null
     */
    private function imageSources(string $src, array $attributes, array $value): ?array
    {
        return '' === $src ? null : $this->imageVariant($src, $attributes['size'] ?? null, $attributes['fit'] ?? null, $value['rotate'] ?? 0, $value['crop'] ?? null);
    }

    /**
     * Variant URLs for an uploaded image: `$cms->imageVariant($url, '800x450')`.
     * Without a size the image is still re-encoded, at most imageMaxWidth wide.
     * $rotate (clockwise 90, 180, 270) and $crop (['x', 'y', 'w', 'h'] shares) turn and cut it first.
     *
     * @return array{src: string, srcset: ?string, width: int, height: int}|null
     */
    public function imageVariant(string $src, mixed $size = null, mixed $fit = null, mixed $rotate = 0, mixed $crop = null): ?array
    {
        try {
            $imageSize = is_string($size) && '' !== $size
                ? ImageSize::parse($size, is_string($fit) ? $fit : null, $this->config->imageSizes)
                : new ImageSize($this->config->imageMaxWidth, null, 'contain');
        } catch (InvalidArgumentException) {
            return null;
        }

        return get(Variants::class)->sources($src, $imageSize, Placement::of($rotate, $crop));
    }

    /** @internal Used by the components. */
    public function blockValue(string $scope, string $name): mixed
    {
        // A preview link shows the drafts of its page (and the shared blocks on it).
        $editor = $this->isEditor();
        $previewing = get(Preview::class)->active();
        $draft = $editor || $previewing && ($this->locales->globalScope() === $scope || $scope === $this->page?->scope());
        $this->cacheTag($scope);

        return $this->blocks->value($scope, $name, draft: $draft);
    }

    /**
     * Tags this page in the page cache, so PageCache::invalidateTag() forgets it:
     * $cms->cacheTag('pricing'). Data tables, pages lists and blocks tag themselves.
     */
    public function cacheTag(string ...$tags): void
    {
        get(PageCacheRules::class)->tag(...$tags);
    }

    /** Value of a global block (`<x-block global>`) in the current language; no fallback to the default language's. */
    public function global(string $name, mixed $default = null): mixed
    {
        return $this->blockValue($this->locales->globalScope(), $name) ?? $default;
    }

    /** A setting's value. */
    public function setting(string $key, mixed $default = null): mixed
    {
        $this->cacheTag($this->locales->globalScope());
        return $this->settings->get($key, $default);
    }

    /** The versioned URL of a file in assets/. */
    public function asset(string $path): string
    {
        return $this->assets->url($path);
    }

    /**
     * Rendered import map + entrypoint module tags.
     *
     * @param string|list<string> $entrypoints
     */
    public function importmap(string|array $entrypoints = 'app', ?string $nonce = null): HtmlString
    {
        return new HtmlString($this->importMap->render(is_string($entrypoints) ? [$entrypoints] : $entrypoints, $nonce ?? $this->cspNonce->current()));
    }

    /** Per-request cryptographic CSP nonce for inline scripts and styles. */
    public function nonce(): string
    {
        return $this->cspNonce->value();
    }

    /**
     * Lists page records, e.g. blog posts:  $cms->pages(under: 'blog', type: 'post')
     * Drafts are included for logged in editors.
     *
     * @return list<Page>
     */
    // @mago-expect lint:excessive-parameter-list the filters of $cms->pages(), passed by name from templates.
    public function pages(?string $under = null, ?string $type = null, string $order = 'newest', int $limit = 0, int $offset = 0, ?string $locale = null): array
    {
        $this->cacheTag('pages');
        return $this->pageRepository->query($under, $type, includeDrafts: $this->isEditor(), order: $order, limit: $limit, offset: $offset, locale: $locale);
    }

    /**
     * Paginates an array of items, reading ?page= (or $param) when $page is null.
     *
     * @template T
     *
     * @param array<array-key, T> $items
     *
     * @return PaginatedData<T>
     */
    public function paginate(array $items, int $perPage = 20, ?int $page = null, string $param = 'page', int $maxLinks = 7): PaginatedData
    {
        $list = array_values($items);
        $current = $this->pageNumber($page, $param);

        return new Paginator(totalItems: count($list), itemsPerPage: max(1, $perPage), currentPage: $current, maxLinks: max(1, $maxLinks))->paginateWith(
            /** @return list<T> */
            static fn (int $limit, int $offset): array => array_slice($list, $offset, $limit),
        );
    }

    /**
     * Paginates page records matching the filters, reading ?page= (or $param) when $page is null.
     *
     * @return PaginatedData<Page>
     */
    // @mago-expect lint:excessive-parameter-list the filters of $cms->pages() plus pagination, passed by name from templates.
    public function paginatePages(
        ?string $under = null,
        ?string $type = null,
        string $order = 'newest',
        int $perPage = 20,
        ?int $page = null,
        string $param = 'page',
        int $maxLinks = 7,
        ?string $locale = null,
    ): PaginatedData {
        $this->cacheTag('pages');
        $editors = $this->isEditor();
        $total = $this->pageRepository->count($under, $type, includeDrafts: $editors, locale: $locale);
        $current = $this->pageNumber($page, $param);

        return new Paginator(totalItems: $total, itemsPerPage: max(1, $perPage), currentPage: $current, maxLinks: max(1, $maxLinks))->paginateWith(
            /** @return list<Page> */
            fn (int $limit, int $offset): array => $this->pageRepository->query(
                $under,
                $type,
                includeDrafts: $editors,
                order: $order,
                limit: $limit,
                offset: $offset,
                locale: $locale,
            ),
        );
    }

    /**
     * URL of a pagination page for the current path, omitting ?page=1 and keeping
     * existing query parameters unless $preserve is false.
     */
    // @mago-expect lint:no-boolean-flag-parameter a template helper: $cms->pageUrl($n, preserve: false) reads best with the flag.
    public function pageUrl(int $page, string $param = 'page', bool $preserve = true): string
    {
        $path = '/' . trim((string) parse_url($this->request()->uri, PHP_URL_PATH), characters: '/');
        $query = $preserve ? $this->request()->query : [];
        unset($query[$param]);

        if ($page > 1) {
            $query[$param] = (string) $page;
        }

        return [] === $query ? $path : $path . '?' . http_build_query($query);
    }

    /** Resolves a positive page number from an explicit argument or the request query. */
    private function pageNumber(?int $page, string $param): int
    {
        if (null !== $page) {
            return max(1, $page);
        }

        /** @var mixed $raw */
        $raw = $this->query($param, 1);

        return is_numeric($raw) ? max(1, (int) $raw) : 1;
    }

    /** The page record at a path in a language (default: the current one); a draft only for editors. */
    public function find(string $path, ?string $locale = null): ?Page
    {
        $page = $this->pageRepository->findByPath($path, $locale);
        $editor = $this->isEditor();

        return null !== $page && ($editor || $page->isPublished()) ? $page : null;
    }

    /**
     * The main menu: published pages marked "Show in menu" (Page panel),
     * in their order; without any, the `menu` setting (or the one named).
     *
     * @return list<array{label: string, url: string, active: bool}>
     */
    public function menu(?string $setting = 'menu'): array
    {
        $pages = array_filter($this->pageRepository->query(order: 'sort', locale: $this->locales->current()), static fn (Page $p): bool => ValueType::yes($p->meta('in_menu')));
        $items = [];

        foreach ($pages as $p) {
            /** @var mixed $label */
            $label = $p->meta('menu_label');
            $items[] = ['label' => is_string($label) && '' !== $label ? $label : $p->title, 'url' => $p->url()];
        }

        if ([] === $items && null !== $setting) {
            /** @var mixed $menu */
            $menu = $this->setting($setting, []);

            /** @var mixed $item */
            foreach (is_array($menu) ? $menu : [] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $items[] = ['label' => Value::text($item['label'] ?? ''), 'url' => Value::text($item['url'] ?? '#')];
            }
        }

        $menu = [];

        foreach ($items as $item) {
            $item['active'] = $this->active($item['url']);
            $menu[] = $item;
        }

        return $menu;
    }

    /**
     * Whether a link points to the current page (or, unless $exact, above it).
     * Links to a part of a page (/#about) and to other sites are never active.
     */
    // @mago-expect lint:no-boolean-flag-parameter a template helper: $cms->active($url, exact: true) reads best with the flag.
    public function active(string $url, bool $exact = false): bool
    {
        if (str_contains($url, '#') || parse_url($url, PHP_URL_HOST) !== null) {
            return false;
        }

        // Both sides are full URLs: with the language prefix on a multilingual site.
        $current = '/' . trim((string) parse_url($this->page?->url() ?? $this->locales->url(''), PHP_URL_PATH), characters: '/');
        $url = '/' . trim((string) parse_url($url, PHP_URL_PATH), characters: '/');
        $home = '/' . trim($this->locales->url(''), characters: '/');

        return $exact || $home === $url ? $current === $url : $current === $url || str_starts_with($current, "{$url}/");
    }

    /** The page title with the site's name, for <title>. */
    public function title(?string $separator = ' – '): string
    {
        $site = (string) $this->setting('site_name', '');
        $title = $this->page->title ?? '';

        if ('' === $title || '' === $this->page?->path) {
            return '' === $site ? $title : $site;
        }

        return '' !== $site && null !== $separator ? $title . $separator . $site : $title;
    }

    /** The current request. */
    public function request(): Request
    {
        return get(Request::class);
    }

    /** Query string value, e.g. `$cms->query('page', 1)`. */
    public function query(string $key, mixed $default = null): mixed
    {
        return $this->request()->query[$key] ?? $default;
    }

    /**
     * True for requests made by htmx (HX-Request header). Templates can use it
     * to return just a fragment:  <?php if ($cms->htmx()): ?> … <?php else: ?> <x-layout> … <?php endif ?>
     * Pass a target id to check which element asked: `$cms->htmx('posts')`.
     */
    public function htmx(?string $target = null): bool
    {
        $htmx = $this->htmxRequest();

        if (! $htmx) {
            return false;
        }

        $asked = $this->htmxTarget();

        return null === $target || $asked === $target;
    }

    /** The id of the element an htmx request (not a boosted link) will swap, if it names one. */
    public function htmxTarget(): ?string
    {
        $htmx = $this->htmxRequest();
        $target = $this->request()->headers->get('hx-target');

        return $htmx && is_string($target) && '' !== $target ? $target : null;
    }

    /** Whether htmx sent the request, not as a boosted link (a whole page). */
    private function htmxRequest(): bool
    {
        $headers = $this->request()->headers;
        $request = $headers->get('hx-request');
        $boosted = $headers->get('hx-boosted');

        return 'true' === $request && 'true' !== $boosted;
    }

    /**
     * The content language of this request (the site's locale on a single-language site).
     *
     * @mutation-free
     */
    public function locale(): string
    {
        return $this->locales->current();
    }

    /**
     * The content languages as code => display name.
     *
     * @return non-empty-array<string, string>
     *
     * @mutation-free
     */
    public function locales(): array
    {
        return $this->locales->locales();
    }

    /** The URL of a path in a language (default: the current one): $cms->url('about', 'de') -> /de/about. */
    public function url(string $path, ?string $locale = null): string
    {
        return $this->locales->url($path, $locale);
    }

    /**
     * The page (default: the current one) in every content language, for a language switcher.
     * `exists` is false where there is no translation: its url then goes to that language's home.
     *
     * @return list<array{locale: string, name: string, url: string, current: bool, exists: bool}>
     */
    public function alternates(?Page $page = null): array
    {
        $alternates = [];

        if (! $this->config->linkTranslations) {
            foreach ($this->locales->locales() as $code => $name) {
                $alternates[] = [
                    'locale' => $code,
                    'name' => $name,
                    'url' => $this->locales->url('', $code),
                    'current' => $this->locales->current() === $code,
                    'exists' => true,
                ];
            }

            return $alternates;
        }

        $page ??= $this->page;
        $stored = null === $page ? [] : $this->pageRepository->translations($page);

        foreach ($this->locales->locales() as $code => $name) {
            $target = $stored[$code] ?? null;
            $hidden = null !== $target && ! $target->isPublished() && ! $this->isEditor();

            if ($hidden) {
                $target = null;
            }

            // A static file page (no record) is the same file in every language.
            if (null === $target && null !== $page && ! $page->exists()) {
                $record = $this->pageRepository->findByPath($page->path, $code);
                $isStatic = null === $record && get(FileRouter::class)->hasStaticRoute($page->path);
                $target = $isStatic ? Page::virtual($page->path, '', $code) : null;
            }

            $alternates[] = [
                'locale' => $code,
                'name' => $name,
                'url' => null === $target ? $this->locales->url('', $code) : $target->url(),
                'current' => $this->locales->current() === $code,
                'exists' => null !== $target,
            ];
        }

        return $alternates;
    }

    /**
     * Starts an RSS 2.0 / Atom 1.0 feed pre-filled from the site settings, BASE_URI and current locale.
     */
    public function feed(
        ?string $title = null,
        ?string $link = null,
        ?string $description = null,
        ?string $selfUrl = null,
        ?string $language = null,
    ): Feed {
        $seo = get(Seo::class);

        if (null === $selfUrl) {
            try {
                $path = '/' . ltrim((string) parse_url($this->request()->uri, PHP_URL_PATH), characters: '/');
                $selfUrl = $seo->absolute($path);
            } catch (Throwable) {
                $selfUrl = null;
            }
        }

        return Feed::make(
            title: $title ?? Value::text($this->setting('site_name', '')),
            link: $link ?? $seo->absolute($this->locales->url('')),
            description: $description ?? Value::text($this->setting('site_description', '')),
            selfUrl: $selfUrl,
            language: $language ?? $this->locales->current(),
        );
    }
}
