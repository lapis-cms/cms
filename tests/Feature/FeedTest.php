<?php

declare(strict_types=1);

use Lapis\View\Cms;

it('serves an RSS 2.0 feed from a route file with published blog posts only', function () {
    $this->fakeMail('https://example.hu');
    $this->settings(['site_name' => 'Lapis News']);
    $this->page('blog/first', 'First Post', type: 'post')->with(['description' => 'Intro to first post.']);
    $this->page('blog/draft', 'Unpublished Draft', type: 'post', status: 'draft');

    // Even as a signed-in editor, drafts must not leak into the feed.
    $this->actingAsEditor();
    $response = $this->visit('/feed.xml')->assertOk();
    $this->assertHeaderContains($response, 'Content-Type', 'application/rss+xml; charset=utf-8');

    $xml = (string) $response->body;
    $dom = new DOMDocument();
    expect($dom->loadXML($xml))->toBeTrue();

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('atom', 'http://www.w3.org/2005/Atom');

    expect($xpath->evaluate('string(/rss/channel/title)'))
        ->toBe('Lapis News')
        ->and($xpath->evaluate('string(/rss/channel/link)'))
        ->toBe('https://example.hu/')
        ->and($xpath->evaluate('string(/rss/channel/atom:link[@rel="self"]/@href)'))
        ->toBe('https://example.hu/feed.xml')
        ->and($xpath->evaluate('count(/rss/channel/item)'))
        ->toBe(1.0)
        ->and($xpath->evaluate('string(/rss/channel/item[1]/title)'))
        ->toBe('First Post')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/link)'))
        ->toBe('https://example.hu/blog/first')
        ->and($xpath->evaluate('string(/rss/channel/item[1]/description)'))
        ->toBe('Intro to first post.');
});

it('includes block HTML content in Atom feeds via contentBlock', function () {
    $this->fakeMail('https://example.hu');
    $this->settings(['site_name' => 'Lapis News']);
    $this->page('blog/story', 'Story', type: 'post')->withBlocks(['body' => ['type' => 'richtext', 'value' => '<p>Full <em>article</em> text.</p>']]);

    $cms = $this->container->get(Cms::class);
    $response = $cms->feed(selfUrl: 'https://example.hu/atom.xml')->fromPages($cms->pages(under: 'blog'), contentBlock: 'body')->atomResponse();

    expect($response->getHeader('Content-Type')?->values)->toBe(['application/atom+xml; charset=utf-8']);

    $dom = new DOMDocument();
    expect($dom->loadXML((string) $response->body))->toBeTrue();

    $xpath = new DOMXPath($dom);
    $xpath->registerNamespace('a', 'http://www.w3.org/2005/Atom');

    expect($xpath->evaluate('string(/a:feed/a:entry[1]/a:content)'))->toBe('<p>Full <em>article</em> text.</p>');
});
