<?php

declare(strict_types=1);

namespace Lapis\Content;

use IntlDateFormatter;
use JsonSerializable;
use Lapis\LapisConfig;
use Lapis\Locale\LocaleContext;
use Override;

use function basename;
use function class_exists;
use function date;
use function html_entity_decode;
use function is_array;
use function is_string;
use function json_decode;
use function Lapis\cms;
use function mb_strlen;
use function mb_substr;
use function rtrim;
use function str_replace;
use function strip_tags;
use function strtotime;
use function Tempest\Container\get;
use function Tempest\Intl\translate;
use function trim;
use function ucfirst;

/**
 * A page record. Static file pages get a record lazily (on first edit),
 * dynamic pages (`[slug].php`) require one to exist.
 *
 * Read-only: a template cannot change $page for what renders after it.
 * A changed copy: $page->with(title: '…').
 *
 * @phpstan-type PageRow array{id: int|string, path: string, type: string, title: string, description: string, status: string, sort: int|string, meta: ?string, published_at: ?string, created_at: ?string, updated_at: ?string, locale?: string, translation_group?: ?string, deleted_at?: ?string, deleted_by?: int|string|null, unpublish_at?: int|string|null}
 */
// @mago-expect lint:cyclomatic-complexity,too-many-methods the page record, read by templates through these small accessors.
final readonly class Page implements JsonSerializable
{
    /** @param array<array-key, mixed> $meta */
    // @mago-expect lint:excessive-parameter-list the columns of a page record.
    public function __construct(
        public ?int $id,
        public string $path,
        public string $type = 'page',
        public string $title = '',
        public string $description = '',
        public string $status = 'draft',
        public int $sort = 0,
        public array $meta = [],
        public ?string $publishedAt = null,
        public ?string $createdAt = null,
        public ?string $updatedAt = null,
        public string $locale = '',
        public ?string $translationGroup = null,
        public ?string $deletedAt = null,
        public ?int $deletedBy = null,
        public ?int $unpublishAt = null,
    ) {}

    /** @param PageRow $row */
    public static function fromRow(array $row): self
    {
        /** @var mixed $meta */
        $meta = json_decode('' === (string) $row['meta'] ? '{}' : (string) $row['meta'], associative: true);

        $rawLocale = $row['locale'] ?? '';
        $deletedBy = $row['deleted_by'] ?? null;

        return new self(
            id: (int) $row['id'],
            path: $row['path'],
            type: $row['type'],
            title: $row['title'],
            description: $row['description'],
            status: $row['status'],
            sort: (int) $row['sort'],
            meta: is_array($meta) ? $meta : [],
            publishedAt: $row['published_at'],
            createdAt: $row['created_at'],
            updatedAt: $row['updated_at'],
            locale: '' === $rawLocale ? get(LapisConfig::class)->locale : $rawLocale,
            translationGroup: $row['translation_group'] ?? null,
            deletedAt: $row['deleted_at'] ?? null,
            deletedBy: null === $deletedBy ? null : (int) $deletedBy,
            unpublishAt: null === ($row['unpublish_at'] ?? null) ? null : (int) $row['unpublish_at'],
        );
    }

    /** A page that is not stored (yet), e.g. a static file page nobody edited; in the given (default: current) language. */
    public static function virtual(string $path, string $title = '', ?string $locale = null): self
    {
        if ('' === $title) {
            $title = '' === $path ? translate('lapis.common.home') : ucfirst(str_replace('-', replace: ' ', subject: basename($path)));
        }

        return new self(id: null, path: $path, title: $title, status: 'published', locale: $locale ?? '');
    }

    /**
     * A copy with some fields changed.
     *
     * @param array<array-key, mixed>|null $meta
     */
    // @mago-expect lint:excessive-parameter-list a copy with any of the record's fields changed, by name.
    public function with(
        ?string $title = null,
        ?string $description = null,
        ?string $path = null,
        ?string $type = null,
        ?string $status = null,
        ?int $sort = null,
        ?array $meta = null,
        ?string $locale = null,
        ?string $translationGroup = null,
    ): self {
        return new self(
            id: $this->id,
            path: $path ?? $this->path,
            type: $type ?? $this->type,
            title: $title ?? $this->title,
            description: $description ?? $this->description,
            status: $status ?? $this->status,
            sort: $sort ?? $this->sort,
            meta: $meta ?? $this->meta,
            publishedAt: $this->publishedAt,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
            locale: $locale ?? $this->locale,
            translationGroup: $translationGroup ?? $this->translationGroup,
            deletedAt: $this->deletedAt,
            deletedBy: $this->deletedBy,
            unpublishAt: $this->unpublishAt,
        );
    }

    /**
     * Whether the page is stored (a virtual page, a file nobody edited, is not).
     *
     * @mutation-free
     */
    public function exists(): bool
    {
        return null !== $this->id;
    }

    /**
     * Whether visitors see the page.
     *
     * @mutation-free
     */
    public function isPublished(): bool
    {
        return 'published' === $this->status && null === $this->deletedAt;
    }

    /**
     * Whether the page is in the trash.
     *
     * @mutation-free
     */
    public function isTrashed(): bool
    {
        return null !== $this->deletedAt;
    }

    /** The page's URL path, with the language's prefix on a multilingual site (/en/about). */
    public function url(): string
    {
        return get(LocaleContext::class)->url($this->path, '' === $this->locale ? null : $this->locale);
    }

    /**
     * The path without a language prefix.
     *
     * @mutation-free
     */
    public function rawPath(): string
    {
        return $this->path;
    }

    /** The last segment of the path, e.g. `hello-world` for `blog/hello-world`. */
    public function slug(): string
    {
        return basename($this->path);
    }

    /** The block scope of the page: its record's, or its path's. */
    public function scope(): string
    {
        if (null !== $this->id) {
            return "page:{$this->id}";
        }

        $default = get(LapisConfig::class)->locale;
        $loc = '' === $this->locale ? $default : $this->locale;

        return $loc === $default ? "path:{$this->path}" : "path:{$loc}:{$this->path}";
    }

    /** Value of a block on this page (draft for editors, published for visitors). */
    public function block(string $name, mixed $default = null): mixed
    {
        return cms()->blockValue($this->scope(), $name) ?? $default;
    }

    /** Plain text value of a block, handy for excerpts. */
    public function text(string $name, int $limit = 0): string
    {
        /** @var mixed $value */
        $value = $this->block($name);
        $text = is_string($value) ? trim(html_entity_decode(strip_tags($value))) : '';

        if ($limit > 0 && mb_strlen($text) > $limit) {
            $text = rtrim(mb_substr($text, start: 0, length: $limit)) . '…';
        }

        return $text;
    }

    /**
     * A value of the page's meta (SEO fields and the like), or the default.
     *
     * @mutation-free
     */
    public function meta(string $key, mixed $default = null): mixed
    {
        return $this->meta[$key] ?? $default;
    }

    /**
     * The publishing date: in the site's locale (e.g. "Nov 24, 2026"), or in
     * a PHP date() format when one is given.
     */
    public function date(?string $format = null): string
    {
        $date = $this->publishedAt ?? $this->createdAt;

        if (! $date) {
            return '';
        }

        $time = (int) strtotime("{$date} UTC");

        $intl = null === $format && class_exists(IntlDateFormatter::class);

        if ($intl) {
            $locale = '' === $this->locale ? get(LocaleContext::class)->current() : $this->locale;

            return (string) new IntlDateFormatter($locale, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE)->format($time);
        }

        return date($format ?? 'Y-m-d', $time);
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'path' => $this->path,
            'rawPath' => $this->path,
            'locale' => $this->locale,
            'translationGroup' => $this->translationGroup,
            'url' => $this->url(),
            'type' => $this->type,
            'title' => $this->title,
            'description' => $this->description,
            'status' => $this->status,
            'sort' => $this->sort,
            'meta' => (object) $this->meta,
            'publishedAt' => $this->publishedAt,
            'updatedAt' => $this->updatedAt,
            'deletedAt' => $this->deletedAt,
            'deletedBy' => $this->deletedBy,
            'unpublishAt' => $this->unpublishAt,
        ];
    }
}
