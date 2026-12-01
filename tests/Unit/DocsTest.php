<?php

declare(strict_types=1);

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\HeadingPermalink\HeadingPermalinkExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/*
 * docs/*.md is the documentation; the documentation site renders it, so the
 * files must hold together on their own: every file has its front matter,
 * and every link to another docs file, to a heading or to a package file
 * points to something that exists.
 */

$docs = dirname(__DIR__, levels: 2) . '/docs';

/** @return array{0: array<string, string>, 1: string} [front matter, Markdown] */
$split = static function (string $text): array {
    if (! preg_match('/\A---\n(.*?)\n---\n/s', $text, $m)) {
        return [[], $text];
    }

    preg_match_all('/^([a-z]+):\s*(.+)$/m', $m[1], $pairs, PREG_SET_ORDER);

    return [array_column($pairs, 2, 1), substr($text, strlen($m[0]))];
};

/** Heading ids as the site gives them (CommonMark's heading permalinks). */
$ids = static function (string $markdown): array {
    $environment = new Environment(['heading_permalink' => ['apply_id_to_heading' => true, 'id_prefix' => '', 'fragment_prefix' => '']]);
    $environment->addExtension(new CommonMarkCoreExtension());
    $environment->addExtension(new TableExtension());
    $environment->addExtension(new HeadingPermalinkExtension());
    $html = new MarkdownConverter($environment)
        ->convert($markdown)
        ->getContent();
    preg_match_all('/<h[1-6][^>]*\bid="([^"]+)"/', $html, $m);

    return $m[1];
};

it('gives every docs file a title, a description, a section and an order', function () use ($docs, $split) {
    foreach (glob("{$docs}/*.md") as $file) {
        [$meta] = $split((string) file_get_contents($file));

        expect($meta)->toHaveKeys(['title', 'description', 'section', 'order'], basename($file));
    }
});

it('writes the prose without semicolons and long dashes', function () use ($docs) {
    $found = [];

    foreach (glob("{$docs}/*.md") as $file) {
        $fenced = false;

        foreach (file($file) as $number => $line) {
            if (str_starts_with(ltrim($line), '```')) {
                $fenced = ! $fenced;

                continue;
            }

            // Code keeps its semicolons: fenced blocks and inline code are left out.
            if (! $fenced && preg_match('/[;–—]/u', (string) preg_replace('/`[^`]*`/', replacement: '', subject: $line))) {
                $found[] = basename($file) . ':' . ($number + 1) . ': ' . trim($line);
            }
        }
    }

    expect($found)->toBeEmpty();
});

it('uses only the callouts the documentation site renders', function () use ($docs) {
    foreach (glob("{$docs}/*.md") as $file) {
        preg_match_all('/^> \[!([A-Z]+)\]/m', (string) file_get_contents($file), $m);

        expect(array_diff($m[1], ['NOTE', 'TIP', 'WARNING']))->toBeEmpty(basename($file));
    }
});

it('links only to docs files, headings and package files that exist', function () use ($docs, $split, $ids) {
    $anchors = [];

    foreach (glob("{$docs}/*.md") as $file) {
        $anchors[basename($file)] = $ids($split((string) file_get_contents($file))[1]);
    }

    $broken = [];

    foreach (glob("{$docs}/*.md") as $file) {
        [, $markdown] = $split((string) file_get_contents($file));
        // Links outside code: drop fenced blocks and inline code first.
        $text = preg_replace(['/```.*?```/s', '/`[^`\n]*`/'], replacement: '', subject: $markdown);
        preg_match_all('/\]\(([^)\s]+)\)/', $text, $links);

        foreach ($links[1] as $link) {
            if (preg_match('#^(https?:|mailto:)#', $link)) {
                continue;
            }

            [$path, $anchor] = array_pad(explode('#', $link, limit: 2), length: 2, value: null);
            $target = '' === $path ? basename($file) : $path;

            $inDocs = str_ends_with($target, '.md') && ! str_contains($target, '/');
            $problem = match (true) {
                ! $inDocs => file_exists("{$docs}/{$path}") ? null : 'no such file in the package',
                ! array_key_exists($target, $anchors) => 'no such docs file',
                null !== $anchor && ! in_array($anchor, $anchors[$target], strict: true) => 'no such heading',
                default => null,
            };

            if (null !== $problem) {
                $broken[] = basename($file) . ": {$link} ({$problem})";
            }
        }
    }

    expect($broken)->toBeEmpty();
});
