<?php

declare(strict_types=1);

namespace Lapis\Assets;

/**
 * Fetches a URL's body. The importmap downloader goes through this so
 * tests can run without network (Lapis\Testing\FakeHttpFetcher).
 *
 * @api
 */
interface HttpFetcher
{
    /** @throws \RuntimeException on network errors and 4xx/5xx responses */
    public function get(string $url): string;

    /**
     * POSTs a JSON body. Never throws: a network error gives status 0.
     *
     * @param array<array-key, mixed> $body
     * @param array<string, string> $headers e.g. an API key
     */
    public function postJson(string $url, array $body, array $headers = []): HttpResult;

    /**
     * POSTs form fields (application/x-www-form-urlencoded), as captcha
     * services want. Never throws: a network error gives status 0.
     *
     * @param array<string, string> $fields
     */
    public function postForm(string $url, array $fields): HttpResult;
}
