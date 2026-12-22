<?php

declare(strict_types=1);

namespace Lapis\Testing;

use Lapis\Assets\HttpFetcher;
use Lapis\Assets\HttpResult;
use Override;
use RuntimeException;

use function fnmatch;
use function preg_replace;

use const FNM_NOESCAPE;

/**
 * Canned responses instead of network calls.
 *
 *   $fetcher = $this->fakeHttp([
 *       'data.jsdelivr.com/v1/packages/npm/htmx.org/resolved*' => '{"version":"2.0.4"}',
 *       'cdn.jsdelivr.net/npm/htmx.org@2.0.4/+esm' => 'export default {}',
 *   ]);
 *
 * Patterns are matched against the URL without its scheme; `*` is a wildcard.
 */
final class FakeHttpFetcher implements HttpFetcher
{
    /** @var list<string> */
    public private(set) array $requested = [];

    /** @var list<array{url: string, body: array, headers: array<string, string>}> */
    public private(set) array $posted = [];

    /**
     * @param array<array-key, mixed> $body
     * @param array<string, string> $headers
     */
    #[Override]
    public function postJson(string $url, array $body, array $headers = []): HttpResult
    {
        $this->posted[] = ['url' => $url, 'body' => $body, 'headers' => $headers];
        $bare = preg_replace('#^https?://#', replacement: '', subject: $url);

        foreach ($this->responses as $pattern => $response) {
            $matches = fnmatch($pattern, $bare, FNM_NOESCAPE);

            if ($matches) {
                return new HttpResult($this->statuses[$pattern] ?? 200, $response);
            }
        }

        return new HttpResult(200, '{}');
    }

    /** Answered like postJson(); `body` holds the fields. @param array<string, string> $fields */
    #[Override]
    public function postForm(string $url, array $fields): HttpResult
    {
        return $this->postJson($url, $fields);
    }

    /** @param array<string, string> $responses pattern => body */
    public function __construct(
        private array $responses = [],
    ) {}

    /** @var array<string, int> pattern => status of a POST's answer (200 when not given) */
    private array $statuses = [];

    /** Adds a canned answer for the URLs matching a pattern; POSTs get the status too (0: no connection). */
    public function respond(string $pattern, string $body, int $status = 200): self
    {
        $this->responses[$pattern] = $body;
        $this->statuses[$pattern] = $status;

        return $this;
    }

    /** @throws RuntimeException no canned answer: a 404 */
    #[Override]
    public function get(string $url): string
    {
        $this->requested[] = $url;
        $bare = preg_replace('#^https?://#', replacement: '', subject: $url);

        foreach ($this->responses as $pattern => $body) {
            $matches = fnmatch($pattern, $bare, FNM_NOESCAPE);

            if ($matches) {
                return $body;
            }
        }

        throw new RuntimeException("Download failed (404): {$url}");
    }
}
