<?php

declare(strict_types=1);

namespace Lapis\Backup;

use SensitiveParameter;

use function array_keys;
use function array_map;
use function gmdate;
use function hash;
use function hash_hmac;
use function implode;
use function ksort;
use function rawurlencode;

/**
 * AWS Signature Version 4 (AWS4-HMAC-SHA256) for S3 requests, the way every
 * S3-compatible storage takes it.
 *
 * @internal
 */
final readonly class SigV4
{
    /** The credentials and the region the signature is for. */
    public function __construct(
        private string $accessKey,
        #[SensitiveParameter]
        private string $secretKey,
        private string $region,
    ) {}

    /**
     * The headers of a signed request: host, x-amz-content-sha256, x-amz-date and Authorization.
     *
     * @param string $path the URL path, already URI-encoded
     * @param string $query the canonical query string (self::query())
     *
     * @return array<string, string>
     *
     * @mutation-free
     */
    // @mago-expect lint:excessive-parameter-list the parts of a request that SigV4 signs.
    public function headers(string $method, string $host, string $path, string $query, string $payloadHash, int $time): array
    {
        $date = gmdate('Ymd', $time);
        $amzDate = "{$date}T" . gmdate('His', $time) . 'Z';
        $scope = "{$date}/{$this->region}/s3/aws4_request";
        // Already in order: the canonical headers are sorted by name.
        $headers = ['host' => $host, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        $signed = implode(';', array_keys($headers));
        $canonical = implode("\n", [
            $method,
            $path,
            $query,
            implode('', array_map(static fn (string $k, string $v): string => "{$k}:{$v}\n", array_keys($headers), $headers)),
            $signed,
            $payloadHash,
        ]);
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonical)]);
        $key = "AWS4{$this->secretKey}";

        foreach ([$date, $this->region, 's3', 'aws4_request'] as $part) {
            $key = hash_hmac('sha256', $part, $key, binary: true);
        }

        $signature = hash_hmac('sha256', $stringToSign, $key);

        return [...$headers, 'Authorization' => "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$scope},SignedHeaders={$signed},Signature={$signature}"];
    }

    /**
     * The canonical query string: sorted by name, names and values URI-encoded.
     *
     * @param array<string, string> $params
     *
     * @pure
     */
    public static function query(array $params): string
    {
        ksort($params);

        return implode('&', array_map(static fn (string $k, string $v): string => rawurlencode($k) . '=' . rawurlencode($v), array_keys($params), $params));
    }
}
