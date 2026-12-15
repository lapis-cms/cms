<?php

declare(strict_types=1);

use Lapis\Content\Page;
use Lapis\Seo\Feed;
use Lapis\Seo\FeedItem;
use Tempest\Http\Status;

/** Parses XML strictly with DOMDocument and asserts it is well-formed. */
$parseXml = static function (string $xml): DOMDocument {
    $dom = new DOMDocument();
    $previous = libxml_use_internal_errors(true);

    try {
        $loaded = $dom->loadXML($xml);
        $errors = libxml_get_errors();
        libxml_clear_errors();
    } finally {
        libxml_use_internal_errors($previous);
    }

    expect($loaded)->toBeTrue()->and($errors)->toBeEmpty();

    return $dom;
};

it('renders valid RSS 2.0 XML with atom self link and RFC 2822 dates', function () use ($parseXml) {
    $feed = Feed::make(
        title: 'Lapis Blog',
        link: 'https://example.com',
        description: 'News and releases',
        selfUrl: 'https://example.com/feed.xml',
        language: 'en',
    )->item(
        title: 'First Post',
        link: 'https://example.com/blog/first',
        published: '2026-12-15 12:30:00',
        summary: 'Short intro.',
        content: '<p>Full <strong>HTML</strong> body.</p>',
        author: 'Jane Doe',
    );

    $xml = $feed->toRss();
    $dom = $parseXml($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');
    $xpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');

    expect($dom->documentElement?->tagName)
        ->toBe('rss')
        ->and($dom->documentElement?->getAttribute('version'))
        ->toBe('2.0')
        ->and($xpath->evaluate('string(/rss/channel/title)'))
        ->toBe('Lapis Blog')
        ->and($xpath->evaluate('string(/rss/channel/link)'))
        ->toBe('https://example.com')
        ->and($xpath->evaluate('string(/rss/channel/description)'))
        ->toBe('News and releases')
        ->and($xpath->evaluate('string(/rss/channel/language)'))
        ->toBe('en')
        ->and($xpath->evaluate('string(/rss/channel/lastBuildDate)'))
        ->toBe('Tue, 15 Dec 2026 12:30:00 +0000')
        ->and($xpath->evaluate('string(/rss/channel/atom:link[@rel="self"]/@href)'))
        ->toBe('https://example.com/feed.xml')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/title)'))
        ->toBe('First Post')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/link)'))
        ->toBe('https://example.com/blog/first')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/guid)'))
        ->toBe('https://example.com/blog/first')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/guid/@isPermaLink)'))
        ->toBe('true')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/pubDate)'))
        ->toBe('Tue, 15 Dec 2026 12:30:00 +0000')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/author)'))
        ->toBe('Jane Doe')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/description)'))
        ->toBe('Short intro.')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/content:encoded)'))
        ->toBe('<p>Full <strong>HTML</strong> body.</p>');
});

it('renders valid Atom 1.0 XML with RFC 3339 timestamps and self link', function () use ($parseXml) {
    $feed = Feed::make(
        title: 'Lapis Blog',
        link: 'https://example.com',
        description: 'News and releases',
        selfUrl: 'https://example.com/atom.xml',
        language: 'en',
    )->item(
        title: 'Second Post',
        link: 'https://example.com/blog/second',
        id: 'urn:uuid:1234',
        published: new DateTimeImmutable('2026-12-15T14:00:00+02:00'),
        updated: new DateTime('2026-12-16 09:15:00', new DateTimeZone('UTC')),
        summary: 'Summary text',
        content: '<p>Hello &amp; welcome</p>',
        author: 'John Smith',
    );

    $xml = $feed->toAtom();
    $dom = $parseXml($xml);
    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');

    expect($dom->documentElement?->tagName)
        ->toBe('feed')
        ->and($dom->documentElement?->getAttribute('xml:lang'))
        ->toBe('en')
        ->and($xpath->evaluate('string(/a:feed/a:title)'))
        ->toBe('Lapis Blog')
        ->and($xpath->evaluate('string(/a:feed/a:id)'))
        ->toBe('https://example.com/atom.xml')
        ->and($xpath->evaluate('string(/a:feed/a:subtitle)'))
        ->toBe('News and releases')
        ->and($xpath->evaluate('string(/a:feed/a:updated)'))
        ->toBe('2026-12-16T09:15:00Z')
        ->and($xpath->evaluate('string(/a:feed/a:link[@rel="alternate"]/@href)'))
        ->toBe('https://example.com')
        ->and($xpath->evaluate('string(/a:feed/a:link[@rel="self"]/@href)'))
        ->toBe('https://example.com/atom.xml')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:id)'))
        ->toBe('urn:uuid:1234')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:published)'))
        ->toBe('2026-12-15T12:00:00Z')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:updated)'))
        ->toBe('2026-12-16T09:15:00Z')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:author/a:name)'))
        ->toBe('John Smith')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:summary)'))
        ->toBe('Summary text')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:content/@type)'))
        ->toBe('html')
        ->and($xpath->evaluate('string(/a:feed/a:entry[1]/a:content)'))
        ->toBe('<p>Hello &amp; welcome</p>');
});

it('keeps the feed immutable when adding items', function () {
    $empty = Feed::make(title: 'Blog', link: 'https://example.com');
    $one = $empty->item(title: 'One', link: 'https://example.com/1');
    $two = $one->withItems([new FeedItem(title: 'Two', link: 'https://example.com/2')]);

    expect($empty->items)->toHaveCount(0)->and($one->items)->toHaveCount(1)->and($two->items)->toHaveCount(2);
});

it('escapes special XML characters, CDATA terminators and strips invalid control characters', function () use ($parseXml) {
    $tricky = "Rock & Roll <script>\"' \x00\x07\x08\x0B\x0C\x1F end";
    $cdataBreak = "<p>Before ]]> After \x00\x08</p>";

    $feed = Feed::make(title: $tricky, link: 'https://example.com/?a=1&b=2', description: $tricky)->item(
        title: $tricky,
        link: 'https://example.com/post?x=1&y=2',
        id: 'non-url-id',
        summary: $tricky,
        content: $cdataBreak,
        author: 'A & B <ab@example.com>',
    );

    $rssDom = $parseXml($feed->toRss());
    $rssXpath = new DOMXPath($rssDom);
    $rssXpath->registerNamespace('content', 'http://purl.org/rss/1.0/modules/content/');

    expect($rssXpath->evaluate('string(/rss/channel/title)'))
        ->toBe("Rock & Roll <script>\"'  end")
        ->and($rssXpath->evaluate('string(/rss/channel/item[1]/guid/@isPermaLink)'))
        ->toBe('false')
        ->and($rssXpath->evaluate('string(/rss/channel/item[1]/content:encoded)'))
        ->toBe('<p>Before ]]> After </p>');

    $atomDom = $parseXml($feed->toAtom());
    $atomXpath = new DOMXPath($atomDom);
    $atomXpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');

    expect($atomXpath->evaluate('string(/a:feed/a:title)'))
        ->toBe("Rock & Roll <script>\"'  end")
        ->and($atomXpath->evaluate('string(/a:feed/a:entry[1]/a:content)'))
        ->toBe('<p>Before ]]> After </p>');
});

it('maps published Page records via fromPages and skips drafts', function () {
    $pages = [
        new Page(
            id: 1,
            path: 'blog/hello',
            type: 'post',
            title: 'Hello World',
            description: 'Welcome to the blog.',
            status: 'published',
            meta: ['author' => 'Alice'],
            publishedAt: '2026-12-10 10:00:00',
            updatedAt: '2026-12-11 11:00:00',
        ),
        new Page(
            id: 2,
            path: 'blog/secret-draft',
            type: 'post',
            title: 'Draft Post',
            status: 'draft',
            publishedAt: '2026-12-12 10:00:00',
        ),
    ];

    $feed = Feed::make(title: 'Blog', link: 'https://example.com/blog')->fromPages($pages);

    expect($feed->items)
        ->toHaveCount(1)
        ->and($feed->items[0]->title)
        ->toBe('Hello World')
        ->and($feed->items[0]->link)
        ->toBe('https://example.com/blog/hello')
        ->and($feed->items[0]->summary)
        ->toBe('Welcome to the blog.')
        ->and($feed->items[0]->author)
        ->toBe('Alice')
        ->and($feed->items[0]->published?->format('Y-m-d\TH:i:s\Z'))
        ->toBe('2026-12-10T10:00:00Z')
        ->and($feed->items[0]->updated?->format('Y-m-d\TH:i:s\Z'))
        ->toBe('2026-12-11T11:00:00Z');

    // Explicit baseUrl overrides the feed link origin.
    $custom = Feed::make(title: 'Blog', link: '/blog')->fromPages($pages, baseUrl: 'https://news.example.org/');
    expect($custom->items[0]->link)->toBe('https://news.example.org/blog/hello');
});

it('returns responses with the right RSS and Atom Content-Type headers', function () {
    $feed = Feed::make(title: 'Blog', link: 'https://example.com');

    $rss = $feed->rssResponse();
    $atom = $feed->atomResponse();

    expect($rss->status)
        ->toBe(Status::OK)
        ->and($rss->getHeader('Content-Type')?->values)
        ->toBe(['application/rss+xml; charset=utf-8'])
        ->and($atom->status)
        ->toBe(Status::OK)
        ->and($atom->getHeader('Content-Type')?->values)
        ->toBe(['application/atom+xml; charset=utf-8']);
});
