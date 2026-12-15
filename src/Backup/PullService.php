<?php

declare(strict_types=1);

namespace Lapis\Backup;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use Lapis\Paths;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use SensitiveParameter;
use Tempest\Container\Singleton;

use function bin2hex;
use function fclose;
use function filter_var;
use function fopen;
use function fwrite;
use function gmdate;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function json_encode;
use function parse_url;
use function random_bytes;
use function rtrim;
use function str_starts_with;
use function strlen;
use function strtolower;
use function Tempest\Clock\now;
use function Tempest\env;
use function Tempest\Support\Filesystem\create_directory;
use function trim;
use function unlink;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;
use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * @internal Downloads a backup archive from a remote Lapis site and restores it locally.
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity handles URL/key validation, HTTP download streaming, gzip verification, safety backup and restore.
final readonly class PullService
{
    /** Endpoint path on the remote Lapis site. */
    public const string ENDPOINT = '/_lapis/api/backup/download';

    /** Gzip file magic bytes (`0x1f 0x8b`). */
    private const string GZIP_MAGIC = "\x1f\x8b";

    /** The backup service, site paths, and optional PSR-18 HTTP client (injectable for tests). */
    public function __construct(
        private BackupService $backups,
        private Paths $paths,
        private ?ClientInterface $http = null,
    ) {}

    /**
     * Validates and normalizes a remote site base URL (`https://` or `http://`).
     *
     * @throws RuntimeException
     */
    public static function normalizeUrl(string $url): string
    {
        $trimmed = rtrim(trim($url), characters: '/');

        if ('' === $trimmed) {
            throw new RuntimeException('Missing remote URL: pass a URL argument or set LAPIS_PULL_URL in .env.');
        }

        $scheme = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = (string) parse_url($trimmed, PHP_URL_HOST);
        $valid = false !== filter_var($trimmed, FILTER_VALIDATE_URL) && ('https' === $scheme || 'http' === $scheme) && '' !== $host;

        if (! $valid) {
            throw new RuntimeException("Invalid remote URL: {$trimmed} (expected https:// or http://).");
        }

        return $trimmed;
    }

    /** Whether the current installation is configured as production (`APP_ENV=production` or `ENVIRONMENT=production`). */
    public static function isProduction(): bool
    {
        $appEnv = strtolower(trim((string) env('APP_ENV', default: '')));
        $environment = strtolower(trim((string) env('ENVIRONMENT', default: '')));

        return 'production' === $appEnv || 'production' === $environment;
    }

    /**
     * Pulls content (database and optional uploads) from a remote Lapis site into this installation.
     *
     * @return array{uploads: int, skipped: list<string>, backup: ?string, bytes: int}
     *
     * @throws RuntimeException
     */
    // @mago-expect lint:no-boolean-flag-parameter mirrors `./lapis pull --uploads=false --no-backup`.
    public function pull(string $url, #[SensitiveParameter] string $key, bool $uploads = true, bool $backup = true): array
    {
        $baseUrl = self::normalizeUrl($url);
        $token = trim($key);

        if ('' === $token) {
            throw new RuntimeException('Missing pull API key: pass --key=... or set LAPIS_PULL_KEY in .env.');
        }

        $dir = $this->paths->storage('backups');
        create_directory($dir, permissions: 0o775);
        $tempFile = $dir . '/.pull-' . bin2hex(random_bytes(8)) . '.tar.gz';

        try {
            $bytes = $this->download($baseUrl, $token, $uploads, $tempFile);

            $safetyBackup = null;

            if ($backup) {
                $stamp = gmdate('Ymd-His', now()->getTimestamp()->getSeconds());
                $safetyBackup = $this->backups->create(name: "pre-pull-{$stamp}")['path'];
            }

            $restored = $this->backups->restore($tempFile);

            return [
                'uploads' => $restored['uploads'],
                'skipped' => $restored['skipped'],
                'backup' => $safetyBackup,
                'bytes' => $bytes,
            ];
        } finally {
            $exists = is_file($tempFile);

            if ($exists) {
                unlink($tempFile);
            }
        }
    }

    /**
     * Streams the remote `.tar.gz` backup to $tempFile and verifies it is a valid gzip archive.
     *
     * @throws RuntimeException
     */
    private function download(string $baseUrl, #[SensitiveParameter] string $token, bool $uploads, string $tempFile): int
    {
        $endpoint = $baseUrl . self::ENDPOINT;
        $payload = json_encode(['uploads' => $uploads], JSON_THROW_ON_ERROR);
        $request = new Request(
            'POST',
            $endpoint,
            [
                'Authorization' => "Bearer {$token}",
                'Content-Type' => 'application/json',
                'Accept' => 'application/gzip, application/json',
            ],
            $payload,
        );

        try {
            $client = $this->http ?? new Client(['timeout' => 3600, 'connect_timeout' => 15, 'http_errors' => false]);
            $response = $client->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new RuntimeException("Could not reach {$endpoint}: {$exception->getMessage()}", previous: $exception);
        }

        $this->assertOkResponse($response, $endpoint);

        return $this->writeArchive($response, $tempFile);
    }

    /** @throws RuntimeException */
    private function assertOkResponse(ResponseInterface $response, string $endpoint): void
    {
        $status = $response->getStatusCode();

        if ($status < 300) {
            return;
        }

        if (401 === $status) {
            throw new RuntimeException('Authentication failed (401): check LAPIS_PULL_KEY on both sites.');
        }

        if (403 === $status) {
            throw new RuntimeException('Access denied (403): the API key does not have backup pull permission (LAPIS_PULL_KEY).');
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) $response->getBody(), associative: true);
        $detail = is_array($decoded) && is_string($decoded['error'] ?? null) ? " ({$decoded['error']})" : '';

        throw new RuntimeException("{$endpoint} answered {$status}{$detail}.");
    }

    /** @throws RuntimeException */
    private function writeArchive(ResponseInterface $response, string $tempFile): int
    {
        $handle = fopen($tempFile, mode: 'wb');

        if (false === $handle) {
            throw new RuntimeException("Cannot write temporary archive {$tempFile}.");
        }

        $bytes = 0;
        $header = '';

        try {
            $body = $response->getBody();
            $eof = $body->eof();

            while (! $eof) {
                $chunk = $body->read(65_536);

                if ('' !== $chunk) {
                    if (strlen($header) < 2) {
                        $header .= $chunk;
                    }

                    $written = fwrite($handle, $chunk);

                    if (false === $written) {
                        throw new RuntimeException("Failed writing temporary archive {$tempFile}.");
                    }

                    $bytes += $written;
                }

                $eof = $body->eof();
            }
        } finally {
            fclose($handle);
        }

        if ($bytes < 2 || ! str_starts_with($header, self::GZIP_MAGIC)) {
            throw new RuntimeException('The remote server did not return a valid .tar.gz backup archive.');
        }

        return $bytes;
    }
}
