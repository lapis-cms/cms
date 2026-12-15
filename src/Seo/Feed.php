<?php

declare(strict_types=1);

namespace Lapis\Seo;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Lapis\Content\Page;
use Tempest\Http\Response;
use Tempest\Http\Responses\Ok;
use Throwable;

use function array_any;
use function gmdate;
use function htmlspecialchars;
use function is_string;
use function ltrim;
use function parse_url;
use function preg_replace;
use function rtrim;
use function str_replace;
use function str_starts_with;

use const ENT_QUOTES;
use const ENT_SUBSTITUTE;
use const ENT_XML1;
use const PHP_URL_HOST;
use const PHP_URL_PORT;
use const PHP_URL_SCHEME;

/**
 * Immutable builder for valid RSS 2.0 and Atom 1.0 feeds.
 *
 *   Feed::make(title: 'Blog', link: 'https://example.com')
 *       ->fromPages($cms->pages(under: 'blog', limit: 20))
 *       ->rssResponse();
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods fluent feed builder and RSS 2.0 / Atom 1.0 renderer.
final readonly class Feed
{
    /** RFC 3339 UTC timestamp format required by Atom 1.0. */
    private const string ATOM_DATE_FORMAT = 'Y-m-d\TH:i:s\Z';

    /**
     * @param list<FeedItem> $items
     */
    // @mago-expect lint:excessive-parameter-list immutable feed metadata and items, constructed via Feed::make().
    public function __construct(
        public string $title,
        public string $link,
        public string $description = '',
        public ?string $selfUrl = null,
        public ?string $language = null,
        public ?string $id = null,
        public ?DateTimeImmutable $updated = null,
        public array $items = [],
    ) {}

    /** Starts a new feed with the given metadata. */
    // @mago-expect lint:excessive-parameter-list named metadata fields of a feed.
    public static function make(
        string $title,
        string $link,
        string $description = '',
        ?string $selfUrl = null,
        ?string $language = null,
        ?string $id = null,
        DateTimeInterface|string|null $updated = null,
    ): self {
        return new self(
            title: $title,
            link: $link,
            description: $description,
            selfUrl: self::nonEmpty($selfUrl),
            language: self::nonEmpty($language),
            id: self::nonEmpty($id),
            updated: self::parseDate($updated),
        );
    }

    /** Returns a copy with an item appended. */
    // @mago-expect lint:excessive-parameter-list named fields of a feed entry.
    public function item(
        string $title,
        string $link,
        ?string $id = null,
        DateTimeInterface|string|null $published = null,
        DateTimeInterface|string|null $updated = null,
        ?string $summary = null,
        ?string $content = null,
        ?string $author = null,
    ): self {
        return $this->withItem(new FeedItem(
            title: $title,
            link: $link,
            id: self::nonEmpty($id),
            published: self::parseDate($published),
            updated: self::parseDate($updated),
            summary: self::nonEmpty($summary),
            content: self::nonEmpty($content),
            author: self::nonEmpty($author),
        ));
    }

    /** Returns a copy with a FeedItem appended. */
    public function withItem(FeedItem $item): self
    {
        return new self(
            title: $this->title,
            link: $this->link,
            description: $this->description,
            selfUrl: $this->selfUrl,
            language: $this->language,
            id: $this->id,
            updated: $this->updated,
            items: [...$this->items, $item],
        );
    }

    /**
     * Returns a copy with all given FeedItems appended.
     *
     * @param iterable<FeedItem> $items
     */
    public function withItems(iterable $items): self
    {
        $all = $this->items;

        foreach ($items as $item) {
            $all[] = $item;
        }

        return new self(
            title: $this->title,
            link: $this->link,
            description: $this->description,
            selfUrl: $this->selfUrl,
            language: $this->language,
            id: $this->id,
            updated: $this->updated,
            items: $all,
        );
    }

    /**
     * Returns a copy with published CMS pages appended as feed items.
     *
     * @param iterable<Page> $pages
     */
    public function fromPages(iterable $pages, string $baseUrl = '', ?string $contentBlock = null): self
    {
        $base = '' === $baseUrl ? self::origin($this->link) : rtrim($baseUrl, characters: '/');
        $items = $this->items;

        foreach ($pages as $page) {
            if (! $page->isPublished()) {
                continue;
            }

            $content = null;

            if (null !== $contentBlock) {
                /** @var mixed $raw */
                $raw = $page->block($contentBlock);
                $content = is_string($raw) ? self::nonEmpty($raw) : null;
            }

            /** @var mixed $rawAuthor */
            $rawAuthor = $page->meta('author');

            $items[] = new FeedItem(
                title: $page->title,
                link: self::resolvePageUrl($page, $base),
                published: self::parseDate($page->publishedAt ?? $page->createdAt),
                updated: self::parseDate($page->updatedAt ?? $page->publishedAt ?? $page->createdAt),
                summary: self::nonEmpty($page->description),
                content: $content,
                author: is_string($rawAuthor) ? self::nonEmpty($rawAuthor) : null,
            );
        }

        return new self(
            title: $this->title,
            link: $this->link,
            description: $this->description,
            selfUrl: $this->selfUrl,
            language: $this->language,
            id: $this->id,
            updated: $this->updated,
            items: $items,
        );
    }

    /** Renders the feed as valid RSS 2.0 XML. */
    public function toRss(): string
    {
        $hasContent = array_any($this->items, static fn (FeedItem $item): bool => null !== $item->content);
        $namespaces = '';

        if (null !== $this->selfUrl) {
            $namespaces .= ' xmlns:atom="http://www.w3.org/2005/Atom"';
        }

        if ($hasContent) {
            $namespaces .= ' xmlns:content="http://purl.org/rss/1.0/modules/content/"';
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= "<rss version=\"2.0\"{$namespaces}>\n";
        $xml .= "  <channel>\n";
        $xml .= '    <title>' . self::escape($this->title) . "</title>\n";
        $xml .= '    <link>' . self::escape($this->link) . "</link>\n";
        $xml .= '    <description>' . self::escape($this->description) . "</description>\n";

        if (null !== $this->language) {
            $xml .= '    <language>' . self::escape($this->language) . "</language>\n";
        }

        $lastBuild = $this->latestDate();

        if (null !== $lastBuild) {
            $xml .= '    <lastBuildDate>' . self::rssDate($lastBuild) . "</lastBuildDate>\n";
        }

        if (null !== $this->selfUrl) {
            $xml .= '    <atom:link href="' . self::escape($this->selfUrl) . "\" rel=\"self\" type=\"application/rss+xml\"/>\n";
        }

        foreach ($this->items as $item) {
            $xml .= $this->renderRssItem($item);
        }

        $xml .= "  </channel>\n";
        $xml .= "</rss>\n";

        return $xml;
    }

    /** Renders the feed as valid Atom 1.0 XML. */
    public function toAtom(): string
    {
        $feedUpdated = $this->latestDate() ?? new DateTimeImmutable();
        $feedId = $this->id ?? $this->selfUrl ?? $this->link;
        $langAttr = null === $this->language ? '' : ' xml:lang="' . self::escape($this->language) . '"';

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= "<feed xmlns=\"http://www.w3.org/2005/Atom\"{$langAttr}>\n";
        $xml .= '  <title>' . self::escape($this->title) . "</title>\n";
        $xml .= '  <id>' . self::escape($feedId) . "</id>\n";
        $xml .= '  <updated>' . self::atomDate($feedUpdated) . "</updated>\n";

        if ('' !== $this->description) {
            $xml .= '  <subtitle>' . self::escape($this->description) . "</subtitle>\n";
        }

        $xml .= '  <link href="' . self::escape($this->link) . "\" rel=\"alternate\" type=\"text/html\"/>\n";

        if (null !== $this->selfUrl) {
            $xml .= '  <link href="' . self::escape($this->selfUrl) . "\" rel=\"self\" type=\"application/atom+xml\"/>\n";
        }

        foreach ($this->items as $item) {
            $xml .= $this->renderAtomEntry($item, $feedUpdated);
        }

        $xml .= "</feed>\n";

        return $xml;
    }

    /** Returns an HTTP 200 response with the RSS 2.0 XML and Content-Type header. */
    public function rssResponse(): Response
    {
        return new Ok($this->toRss())->addHeader('Content-Type', 'application/rss+xml; charset=utf-8');
    }

    /** Returns an HTTP 200 response with the Atom 1.0 XML and Content-Type header. */
    public function atomResponse(): Response
    {
        return new Ok($this->toAtom())->addHeader('Content-Type', 'application/atom+xml; charset=utf-8');
    }

    /** Renders one RSS 2.0 <item> element. */
    private function renderRssItem(FeedItem $item): string
    {
        $guid = $item->id ?? $item->link;
        $isPermaLink = str_starts_with($guid, 'http://') || str_starts_with($guid, 'https://') ? 'true' : 'false';
        $pubDate = $item->published ?? $item->updated;

        $xml = "    <item>\n";
        $xml .= '      <title>' . self::escape($item->title) . "</title>\n";
        $xml .= '      <link>' . self::escape($item->link) . "</link>\n";
        $xml .= "      <guid isPermaLink=\"{$isPermaLink}\">" . self::escape($guid) . "</guid>\n";

        if (null !== $pubDate) {
            $xml .= '      <pubDate>' . self::rssDate($pubDate) . "</pubDate>\n";
        }

        if (null !== $item->author) {
            $xml .= '      <author>' . self::escape($item->author) . "</author>\n";
        }

        if (null !== $item->summary) {
            $xml .= '      <description>' . self::escape($item->summary) . "</description>\n";
        }

        if (null !== $item->content) {
            $xml .= '      <content:encoded>' . self::cdata($item->content) . "</content:encoded>\n";
        }

        $xml .= "    </item>\n";

        return $xml;
    }

    /** Renders one Atom 1.0 <entry> element. */
    private function renderAtomEntry(FeedItem $item, DateTimeImmutable $fallbackUpdated): string
    {
        $entryId = $item->id ?? $item->link;
        $entryUpdated = $item->updated ?? $item->published ?? $fallbackUpdated;

        $xml = "  <entry>\n";
        $xml .= '    <title>' . self::escape($item->title) . "</title>\n";
        $xml .= '    <id>' . self::escape($entryId) . "</id>\n";
        $xml .= '    <link href="' . self::escape($item->link) . "\" rel=\"alternate\" type=\"text/html\"/>\n";

        if (null !== $item->published) {
            $xml .= '    <published>' . self::atomDate($item->published) . "</published>\n";
        }

        $xml .= '    <updated>' . self::atomDate($entryUpdated) . "</updated>\n";

        if (null !== $item->author) {
            $xml .= '    <author><name>' . self::escape($item->author) . "</name></author>\n";
        }

        if (null !== $item->summary) {
            $xml .= '    <summary>' . self::escape($item->summary) . "</summary>\n";
        }

        if (null !== $item->content) {
            $xml .= '    <content type="html">' . self::escape($item->content) . "</content>\n";
        }

        $xml .= "  </entry>\n";

        return $xml;
    }

    /** The feed's explicit updated date, or the newest item timestamp. */
    private function latestDate(): ?DateTimeImmutable
    {
        if (null !== $this->updated) {
            return $this->updated;
        }

        $latest = null;

        foreach ($this->items as $item) {
            $candidate = $item->updated ?? $item->published;

            if (null === $candidate) {
                continue;
            }

            if (null === $latest || $candidate > $latest) {
                $latest = $candidate;
            }
        }

        return $latest;
    }

    /** Parses a date string or DateTimeInterface into a DateTimeImmutable (UTC when no timezone is given). */
    private static function parseDate(DateTimeInterface|string|null $value): ?DateTimeImmutable
    {
        if (null === $value || '' === $value) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value;
        }

        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value);
        }

        try {
            return new DateTimeImmutable($value, new DateTimeZone('UTC'));
        } catch (DateMalformedStringException|DateInvalidTimeZoneException) {
            return null;
        }
    }

    /** Formats a timestamp as RFC 2822 in UTC for RSS 2.0. */
    private static function rssDate(DateTimeImmutable $date): string
    {
        return gmdate(DateTimeInterface::RSS, $date->getTimestamp());
    }

    /** Formats a timestamp as RFC 3339 in UTC for Atom 1.0. */
    private static function atomDate(DateTimeImmutable $date): string
    {
        return gmdate(self::ATOM_DATE_FORMAT, $date->getTimestamp());
    }

    /** Builds the absolute (or relative) URL of a page. */
    private static function resolvePageUrl(Page $page, string $base): string
    {
        try {
            $path = $page->url();
        } catch (Throwable) {
            $path = '/' . ltrim($page->path, characters: '/');
        }

        $normalized = '/' . ltrim($path, characters: '/');

        return '' === $base ? $normalized : $base . $normalized;
    }

    /** Extracts scheme + host (+ port) from a URL, or '' when it is relative. */
    private static function origin(string $url): string
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($scheme) || ! is_string($host)) {
            return '';
        }

        $port = parse_url($url, PHP_URL_PORT);

        return "{$scheme}://{$host}" . (null === $port ? '' : ":{$port}");
    }

    /** Strips characters illegal in XML 1.0 (control chars except tab/LF/CR, FFFE, FFFF). */
    private static function cleanXml(string $value): string
    {
        $cleaned = preg_replace('/[^\x09\x0A\x0D\x20-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', replacement: '', subject: $value);

        if (null === $cleaned) {
            $cleaned = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', replacement: '', subject: $value);
        }

        return $cleaned;
    }

    /** Escapes text for XML 1.0 elements and attributes after stripping illegal control chars. */
    private static function escape(string $value): string
    {
        return htmlspecialchars(self::cleanXml($value), flags: ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, encoding: 'UTF-8');
    }

    /** Wraps content in a CDATA section, safely splitting any closing ]]> sequence. */
    private static function cdata(string $value): string
    {
        return '<![CDATA[' . str_replace(']]>', replace: ']]]]><![CDATA[>', subject: self::cleanXml($value)) . ']]>';
    }

    /** Returns null for empty strings. */
    private static function nonEmpty(?string $value): ?string
    {
        return null === $value || '' === $value ? null : $value;
    }
}
