<?php

declare(strict_types=1);

namespace Lapis\Backup;

use DOMDocument;
use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Utils;
use Lapis\Forms\CaptchaKeys;
use Lapis\SiteCodeWasInvalid;
use Override;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;

use function array_map;
use function array_search;
use function explode;
use function hash_file;
use function implode;
use function is_bool;
use function preg_match;
use function rawurlencode;
use function rtrim;
use function strlen;
use function strtolower;
use function substr;
use function Tempest\Clock\now;
use function Tempest\env;

use const LIBXML_NOERROR;
use const LIBXML_NONET;
use const LIBXML_NOWARNING;

/**
 * Backups copied to S3-compatible storage: AWS S3, Cloudflare R2, MinIO,
 * Backblaze B2, DigitalOcean Spaces, Hetzner Object Storage…
 *
 *   backupOffsite: S3Target::fromEnv()    // BACKUP_S3_BUCKET, BACKUP_S3_KEY, … in .env
 *
 * Requests are signed with AWS Signature Version 4 (SigV4) and sent with Guzzle.
 */
// @mago-expect lint:cyclomatic-complexity the S3 calls with their error cases, and the option checks.
final readonly class S3Target implements OffsiteTarget
{
    /** The SHA-256 of an empty body. */
    private const string EMPTY = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** Signs the requests. */
    private SigV4 $signer;

    /**
     * Checks the options: a missing or malformed one is a mistake in lapis.config.php or .env (SiteCodeWasInvalid).
     *
     * @param ?string $endpoint null: AWS S3 in $region. R2: https://<account>.r2.cloudflarestorage.com
     * @param string $region R2 takes 'auto', the others their region
     * @param string $prefix a folder in the bucket ('' the top)
     * @param ?bool $pathStyle the bucket in the path (host/bucket/key), not in the host; null: with a custom endpoint
     * @param ?ClientInterface $http a test gives Guzzle with a MockHandler
     */
    // @mago-expect lint:excessive-parameter-list the target's options, named in lapis.config.php or read by fromEnv().
    public function __construct(
        public string $bucket,
        public string $accessKey,
        #[SensitiveParameter]
        string $secretKey,
        public ?string $endpoint = null,
        public string $region = 'us-east-1',
        public string $prefix = '',
        public ?bool $pathStyle = null,
        private ?ClientInterface $http = null,
    ) {
        // Each rule is one line: the message => whether the option passes.
        $rules = [
            "bucket '{$bucket}' is no bucket name (BACKUP_S3_BUCKET)" => 1 === preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{1,61}[A-Za-z0-9]$/', $bucket),
            'the access key is empty (BACKUP_S3_KEY)' => '' !== $accessKey,
            'the secret key is empty (BACKUP_S3_SECRET)' => '' !== $secretKey,
            "endpoint '{$endpoint}' must be like https://host[:port] (BACKUP_S3_ENDPOINT)" => 1 === preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?/?$#', $endpoint ?? 'https://aws'),
            "region '{$region}' is no region (BACKUP_S3_REGION)" => 1 === preg_match('/^[a-z0-9-]+$/', $region),
            "prefix '{$prefix}' must be a folder like backups/site, no / at its ends (BACKUP_S3_PREFIX)" => 1 === preg_match(
                '#^([A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*)?$#',
                $prefix,
            ),
        ];
        $error = array_search(false, $rules, strict: true);

        if (false !== $error) {
            throw new SiteCodeWasInvalid("lapis.config.php backupOffsite (S3Target): {$error}.");
        }

        $this->signer = new SigV4($accessKey, $secretKey, $region);
    }

    /** The target from .env, or null without BACKUP_S3_BUCKET (offsite backups off). */
    public static function fromEnv(): ?self
    {
        $bucket = CaptchaKeys::env('BACKUP_S3_BUCKET');
        /** @var mixed $pathStyle Tempest's env() gives true and false as booleans */
        $pathStyle = env('BACKUP_S3_PATH_STYLE');

        return null === $bucket
            ? null
            : new self(
                bucket: $bucket,
                accessKey: CaptchaKeys::env('BACKUP_S3_KEY') ?? '',
                secretKey: CaptchaKeys::env('BACKUP_S3_SECRET') ?? '',
                endpoint: CaptchaKeys::env('BACKUP_S3_ENDPOINT'),
                region: CaptchaKeys::env('BACKUP_S3_REGION') ?? 'us-east-1',
                prefix: CaptchaKeys::env('BACKUP_S3_PREFIX') ?? '',
                pathStyle: is_bool($pathStyle) ? $pathStyle : null,
            );
    }

    /** s3://bucket/prefix */
    #[Override]
    public function name(): string
    {
        return "s3://{$this->bucket}" . ('' === $this->prefix ? '' : "/{$this->prefix}");
    }

    /** @throws RuntimeException */
    #[Override]
    public function upload(string $file, string $name): void
    {
        $hash = hash_file('sha256', $file);

        if (false === $hash) {
            throw new RuntimeException("Cannot read {$file}.");
        }

        // shortcut: a single PUT, so archives over 5 GB fail; multipart upload once sites get that big.
        $this->send('PUT', $this->key($name), [], $hash, Utils::tryFopen($file, 'r'));
    }

    /**
     * ListObjectsV2 under the prefix, page by page.
     *
     * @throws RuntimeException
     */
    #[Override]
    public function list(): array
    {
        $prefix = '' === $this->prefix ? '' : "{$this->prefix}/";
        $names = [];
        $token = '';

        do {
            $query = ['list-type' => '2', 'prefix' => $prefix, 'delimiter' => '/'];
            $page = self::parseList((string) $this->send('GET', '', '' === $token ? $query : [...$query, 'continuation-token' => $token])->getBody());

            foreach ($page['keys'] as $key) {
                $names[] = substr($key, strlen($prefix));
            }

            $token = $page['next'];
        } while ('' !== $token);

        return $names;
    }

    /** @throws RuntimeException */
    #[Override]
    public function delete(string $name): void
    {
        $this->send('DELETE', $this->key($name));
    }

    /**
     * The keys and the next page's token ('' on the last page) of a ListObjectsV2 answer.
     *
     * @return array{keys: list<string>, next: string}
     *
     * @throws RuntimeException
     */
    public static function parseList(string $xml): array
    {
        $document = new DOMDocument();
        $loaded = '' !== $xml && $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

        if (! $loaded) {
            throw new RuntimeException('The bucket listing is no XML.');
        }

        $keys = [];

        foreach ($document->getElementsByTagName('Key') as $key) {
            $keys[] = $key->textContent;
        }

        $truncated = 'true' === $document->getElementsByTagName('IsTruncated')->item(0)?->textContent;

        return ['keys' => $keys, 'next' => $truncated ? (string) $document->getElementsByTagName('NextContinuationToken')->item(0)?->textContent : ''];
    }

    /**
     * Where an object is (the bucket with ''): [scheme, host, URI-encoded path].
     *
     * @return array{0: string, 1: string, 2: string}
     *
     * @mutation-free
     */
    public function url(string $key): array
    {
        $parts = explode('://', rtrim($this->endpoint ?? "https://s3.{$this->region}.amazonaws.com", characters: '/'), limit: 2);
        $scheme = $parts[0];
        $authority = strtolower($parts[1] ?? '');
        $encoded = implode('/', array_map(rawurlencode(...), explode('/', $key)));

        return (
            $this->pathStyle ?? null !== $this->endpoint
                ? [$scheme, $authority, "/{$this->bucket}/{$encoded}"]
                : [$scheme, strtolower($this->bucket) . ".{$authority}", "/{$encoded}"]
        );
    }

    /**
     * The object key of a backup: prefix/name.
     *
     * @throws RuntimeException
     */
    private function key(string $name): string
    {
        $valid = 1 === preg_match('/^[A-Za-z0-9_-][A-Za-z0-9._-]*$/', $name);

        if (! $valid) {
            throw new RuntimeException("Not a backup name: {$name}");
        }

        return '' === $this->prefix ? $name : "{$this->prefix}/{$name}";
    }

    /**
     * Sends a signed request; an error status throws with S3's error code.
     *
     * @param array<string, string> $query
     * @param resource|null $body
     *
     * @throws RuntimeException
     */
    private function send(string $method, string $key, array $query = [], string $payloadHash = self::EMPTY, mixed $body = null): ResponseInterface
    {
        [$scheme, $host, $path] = $this->url($key);
        $canonicalQuery = SigV4::query($query);
        $headers = $this->signer->headers($method, $host, $path, $canonicalQuery, $payloadHash, now()->getTimestamp()->getSeconds());
        $url = "{$scheme}://{$host}{$path}" . ('' === $canonicalQuery ? '' : "?{$canonicalQuery}");

        try {
            $response = ($this->http ?? new Client(['timeout' => 3600, 'connect_timeout' => 10]))->sendRequest(new Request($method, $url, $headers, $body));
        } catch (ClientExceptionInterface $exception) {
            throw new RuntimeException("{$this->name()}: {$exception->getMessage()}", previous: $exception);
        }

        $status = $response->getStatusCode();

        if ($status >= 300) {
            $code = [];
            preg_match('#<Code>([^<]+)</Code>#', (string) $response->getBody(), $code);
            $detail = null === ($code[1] ?? null) ? '' : " ({$code[1]})";

            throw new RuntimeException("{$this->name()}: {$method} answered {$status}{$detail}");
        }

        return $response;
    }
}
