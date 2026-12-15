<?php

declare(strict_types=1);

namespace Lapis\Tests;

use Lapis\Assets\HttpFetcher;
use Lapis\Content\PageRepository;
use Lapis\Database\RateLimiter;
use Lapis\Forms\Captcha;
use Lapis\Forms\SpamGuard;
use Lapis\LapisConfig;
use Tempest\Container\Container;
use Tempest\Cryptography\Signing\Signer;

use function array_map;
use function end;
use function html_entity_decode;
use function json_decode;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function trim;

use const PREG_SET_ORDER;

/** What several Pest files of the feature tests share. */
final class Helpers
{
    /** The headers of a JSON request. */
    public const array JSON = ['Content-Type' => 'application/json'];

    /** The forms' spam guard with this captcha (the rest of the site's config at its defaults). */
    public static function withCaptcha(Container $container, Captcha $captcha): void
    {
        $container->singleton(
            SpamGuard::class,
            new SpamGuard($container->get(RateLimiter::class), new LapisConfig(captcha: $captcha), $container->get(HttpFetcher::class), $container->get(Signer::class)),
        );
    }

    /** Valid input of the fixture form (call with $this->formToken() merged in). */
    public static function formInput(array $overrides = []): array
    {
        return [
            ...[
                'name' => 'Test User',
                'email' => 'user@example.com',
                'phone' => '+36 30 123 4567',
                'topic' => 'appointment',
                'message' => "Hello!\nI would like an appointment.",
                'privacy' => '1',
            ],
            ...$overrides,
        ];
    }

    /** The reset link from the last e-mail. */
    public static function resetToken(object $mailer): string
    {
        $sent = $mailer->sent;
        $mail = end($sent);
        preg_match('#/_lapis/password/reset\?token=([A-Za-z0-9_-]+)#', (string) $mail->text, $m);

        return $m[1] ?? '';
    }

    /** Texts of the items: [[title, price], …] */
    public static function priceItems(string $html): array
    {
        preg_match_all('#<li [^>]*class="price[^"]*"[^>]*>\s*<h3[^>]*>(.*?)</h3>\s*<p[^>]*>(.*?)</p>#s', $html, $m, PREG_SET_ORDER);

        return array_map(static fn ($item) => [html_entity_decode(trim($item[1])), html_entity_decode(trim($item[2]))], $m);
    }

    /** The sections of an <x-sections> list, in order: the class of each one's root element (the fixture's section types), not the editor's templates. */
    public static function sections(string $html): array
    {
        preg_match_all('#<(?:section|aside) class="([a-z]+)">#', (string) preg_replace('#<template\b.*?</template>#s', replacement: '', subject: $html), $m);

        return $m[1];
    }

    /** The block scope of the page record at a path. */
    public static function pageScope(Container $container, string $path): string
    {
        $id = $container->get(PageRepository::class)->findByPath($path)?->id;

        return "page:{$id}";
    }

    /** The JSON-LD blocks of a response, decoded. */
    public static function jsonLd(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);

        return array_map(static fn (string $json) => json_decode($json, associative: true), $m[1]);
    }
}
