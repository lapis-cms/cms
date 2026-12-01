<?php

declare(strict_types=1);

namespace Lapis\Assets;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use InvalidArgumentException;
use JsonException;
use Override;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Tempest\Http\Response;
use Tempest\HttpClient\Driver\Psr18Driver;
use Tempest\HttpClient\GenericHttpClient;
use Tempest\HttpClient\HttpClient;
use Throwable;

use function http_build_query;
use function is_string;
use function json_encode;
use function str_starts_with;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Tempest's HTTP client (its PSR-18 driver, over Guzzle), with Lapis's limits:
 * a POST (a webhook, a spam check, IndexNow) runs inside a visitor's request,
 * so it gives up after 5 seconds; a download after 30. Neither needs
 * allow_url_fopen, which many hosts switch off.
 */
// @mago-expect lint:cyclomatic-complexity the HTTP edge: JSON calls, downloads and following redirects by hand (PSR-18 does not), with their error cases.
final readonly class TempestHttpFetcher implements HttpFetcher
{
    /** Sent with every request: jsDelivr asks clients to name themselves. */
    private const array HEADERS = ['User-Agent' => 'lapis-cms'];

    /** PSR-18 clients do not follow redirects; a download does, this many. */
    private const int REDIRECTS = 5;

    /** The client of API calls (JSON). */
    private HttpClient $calls;

    /** The client of downloads (any body). */
    private HttpClient $downloads;

    /** The PSR-18 client of $calls itself: Tempest's client sends only JSON bodies (docs/tempest-workarounds.md). */
    private ClientInterface $forms;

    /** The PSR-18 clients behind Tempest's: Guzzle with the limits above (a test gives Tempest's MockClient). */
    public function __construct(?ClientInterface $calls = null, ?ClientInterface $downloads = null)
    {
        $this->forms = $calls ?? new Client(['timeout' => 5, 'connect_timeout' => 5]);
        $this->calls = self::client($this->forms);
        $this->downloads = self::client($downloads ?? new Client(['timeout' => 30, 'connect_timeout' => 5]));
    }

    /**
     * Never throws: a network error, a timeout or a body that is no JSON gives status 0.
     *
     * @param array<array-key, mixed> $body
     * @param array<string, string> $headers
     */
    #[Override]
    public function postJson(string $url, array $body, array $headers = []): HttpResult
    {
        try {
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return new HttpResult(0);
        }

        return $this->post($url, [...self::HEADERS, ...$headers, 'Content-Type' => 'application/json; charset=utf-8'], $json);
    }

    /** @param array<string, string> $fields */
    #[Override]
    public function postForm(string $url, array $fields): HttpResult
    {
        $factory = new HttpFactory();

        try {
            $request = $factory
                ->createRequest('POST', $url)
                ->withHeader('User-Agent', self::HEADERS['User-Agent'])
                ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
                ->withBody($factory->createStream(http_build_query($fields)));
            $response = $this->forms->sendRequest($request);
        } catch (Throwable) {
            return new HttpResult(0);
        }

        return new HttpResult($response->getStatusCode(), (string) $response->getBody());
    }

    /** @param array<string, string> $headers */
    private function post(string $url, array $headers, string $body): HttpResult
    {
        try {
            $response = $this->calls->post($url, $headers, $body);
        } catch (Throwable) {
            // A network error or a timeout. (A status Tempest has no case for reads as its class: 520 is 500.)
            return new HttpResult(0);
        }

        return new HttpResult($response->status->value, is_string($response->body) ? $response->body : '');
    }

    /**
     * Follows up to five redirects, never from https to plain http.
     *
     * @throws RuntimeException a network error, a timeout, a 4xx or 5xx, too many redirects
     */
    #[Override]
    public function get(string $url): string
    {
        $current = $url;

        for ($hop = 0; $hop <= self::REDIRECTS; $hop++) {
            $response = $this->download($current, $url);
            $status = $response->status->value;
            $location = self::location($response);

            if (null === $location || $status < 300 || $status >= 400) {
                return $status < 400 && is_string($response->body) ? $response->body : throw new RuntimeException("Download failed ({$status}): {$url}");
            }

            $current = self::resolve($current, $location, $url);

            if (str_starts_with($url, 'https://') && ! str_starts_with($current, 'https://')) {
                break;
            }
        }

        throw new RuntimeException("Download failed (too many redirects): {$url}");
    }

    /** @throws RuntimeException a network error or a timeout */
    private function download(string $current, string $url): Response
    {
        try {
            return $this->downloads->get($current, self::HEADERS);
        } catch (Throwable $e) {
            throw new RuntimeException("Download failed (0): {$url}", previous: $e);
        }
    }

    /** The Location header, null without one. */
    private static function location(Response $response): ?string
    {
        return self::nonEmpty($response->getHeader('Location')?->first());
    }

    /** The value if it is a non-empty string, else null. */
    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && '' !== $value ? $value : null;
    }

    /** @throws RuntimeException a Location that is no address */
    private static function resolve(string $base, string $location, string $url): string
    {
        try {
            return (string) UriResolver::resolve(Utils::uriFor($base), Utils::uriFor($location));
        } catch (InvalidArgumentException $e) {
            throw new RuntimeException("Download failed (a bad redirect): {$url}", previous: $e);
        }
    }

    /** A Tempest client over a PSR-18 client. */
    private static function client(ClientInterface $client): HttpClient
    {
        $factory = new HttpFactory();

        return new GenericHttpClient(new Psr18Driver(
            client: $client,
            uriFactory: $factory,
            requestFactory: $factory,
            streamFactory: $factory,
        ));
    }
}
