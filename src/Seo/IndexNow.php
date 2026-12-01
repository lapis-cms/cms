<?php

declare(strict_types=1);

namespace Lapis\Seo;

use Lapis\Assets\HttpFetcher;
use Lapis\Assets\HttpResult;
use Lapis\LapisConfig;
use Lapis\Paths;
use Tempest\Container\Singleton;
use Tempest\Core\DeferredTasks;

use function array_keys;
use function array_slice;
use function bin2hex;
use function file_get_contents;
use function file_put_contents;
use function is_file;
use function ltrim;
use function parse_url;
use function random_bytes;
use function str_starts_with;
use function Tempest\Container\get;
use function Tempest\env;
use function trim;

use const PHP_SAPI;
use const PHP_URL_HOST;

/**
 * Tells search engines (Bing, Yandex, Seznam, … via api.indexnow.org) which
 * pages changed, right after publishing. Only in production with an https
 * BASE_URI; off with LapisConfig indexNow: false. The ping is sent after the
 * response, the editor does not wait for it.
 */
#[Singleton]
final class IndexNow
{
    /** Where the changed addresses go: IndexNow's shared endpoint, which passes them on to Bing, Yandex and the others. */
    public const string ENDPOINT = 'https://api.indexnow.org/indexnow';
    /** Where the site serves its key, so IndexNow can check the ping comes from it. */
    public const string KEY_PATH = '/_lapis/indexnow-key.txt';

    /** @var array<string, true> */
    private array $queue = [];

    /** The site's addresses, its folders, the configuration and the fetcher the ping is sent with. */
    public function __construct(
        private readonly Seo $seo,
        private readonly Paths $paths,
        private readonly LapisConfig $config,
        private readonly HttpFetcher $http,
    ) {}

    /** Whether to ping: indexNow on, in production, with an https BASE_URI. */
    public function enabled(): bool
    {
        return $this->config->indexNow && env('ENVIRONMENT', default: 'local') === 'production' && str_starts_with($this->seo->base(), 'https://');
    }

    /** The site's key (made once, stored in storage/content). */
    public function key(): string
    {
        $file = $this->paths->content('indexnow.key');

        $isFile = is_file($file);

        if (! $isFile) {
            file_put_contents($file, bin2hex(random_bytes(16)));
        }

        return trim((string) file_get_contents($file));
    }

    /** @param list<string> $paths site paths without leading slash */
    public function queue(array $paths): void
    {
        foreach ($paths as $path) {
            $this->queue[$this->seo->absolute('/' . ltrim($path, characters: '/'))] = true;
        }

        // After the editor's response (Tempest's deferred tasks), once per request, however many changes.
        if (PHP_SAPI !== 'cli') {
            get(DeferredTasks::class)->add(function (): void {
                $this->flush();
            }, name: 'lapis.indexnow');
        }
    }

    /** @return list<string> */
    public function queued(): array
    {
        return array_keys($this->queue);
    }

    /** Sends the queued addresses in one request, and empties the queue; null when there was nothing to send. */
    public function flush(): ?HttpResult
    {
        $send = [] !== $this->queue && $this->enabled();

        if (! $send) {
            $this->queue = [];

            return null;
        }

        $urls = array_slice(array_keys($this->queue), offset: 0, length: 10_000);
        $this->queue = [];

        return $this->http->postJson(self::ENDPOINT, [
            'host' => (string) parse_url($this->seo->base(), PHP_URL_HOST),
            'key' => $this->key(),
            'keyLocation' => $this->seo->base() . self::KEY_PATH,
            'urlList' => $urls,
        ]);
    }
}
