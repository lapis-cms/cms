<?php

declare(strict_types=1);

namespace Lapis\Console;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use JsonException;
use Lapis\Lapis;
use Lapis\Paths;
use Throwable;

use function array_filter;
use function array_key_exists;
use function dirname;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function in_array;
use function is_array;
use function is_dir;
use function is_file;
use function is_int;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function ltrim;
use function preg_match;
use function strtolower;
use function Tempest\Clock\now;
use function Tempest\env;
use function Tempest\Support\Filesystem\create_directory;
use function trim;
use function version_compare;

use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * Checks Packagist for newer stable releases of `lapis/cms` and any security
 * advisories affecting the installed version, caching the result for 24 hours
 * in `storage/cache/update-check.json`.
 *
 * @phpstan-type Advisory array{title: string, cve: ?string, affectedVersions: string, link: ?string}
 * @phpstan-type CheckResult array{checked_at: int, latest: ?string, advisories: list<Advisory>}
 * @phpstan-type DoctorCheck array{0: 'ok'|'warn'|'fail'|'info', 1: string, 2: string}
 */
// @mago-expect lint:cyclomatic-complexity,kan-defect handles Packagist metadata, security advisories, constraint matching and 24-hour file caching in one cohesive checker.
final readonly class UpdateChecker
{
    /** Composer package name checked on Packagist. */
    public const string PACKAGE = 'lapis/cms';

    /** Packagist v2 package metadata endpoint. */
    public const string METADATA_URL = 'https://repo.packagist.org/p2/lapis/cms.json';

    /** Packagist security advisories endpoint. */
    public const string ADVISORIES_URL = 'https://packagist.org/api/security-advisories/?packages[]=lapis/cms';

    /** Cache filename inside `storage/cache/`. */
    public const string CACHE_FILE = 'update-check.json';

    /** Cache lifetime in seconds (24 hours). */
    public const int TTL = 86_400;

    /** Short HTTP timeout in seconds so `doctor` never hangs when offline. */
    private const int TIMEOUT = 4;

    /**
     * @param Paths $paths Site paths (for `storage/cache/update-check.json`).
     * @param ClientInterface|null $http Optional Guzzle client (inject with MockHandler in tests).
     * @param string|null $currentVersion Override installed version (defaults to `Lapis::VERSION`).
     */
    public function __construct(
        private Paths $paths,
        private ?ClientInterface $http = null,
        private ?string $currentVersion = null,
    ) {}

    /**
     * Whether update checking is active in the current environment.
     *
     * Disabled when `LAPIS_UPDATE_CHECK=0` (or `false`), and skipped during
     * automated tests (`ENVIRONMENT=testing` or `APP_ENV=testing`) unless an
     * explicit HTTP client was injected.
     */
    public function isEnabled(): bool
    {
        $flag = strtolower(trim((string) env('LAPIS_UPDATE_CHECK', default: '')));

        if (in_array($flag, ['0', 'false', 'off', 'no'], strict: true)) {
            return false;
        }

        if (null !== $this->http) {
            return true;
        }

        $environment = strtolower(trim((string) env('ENVIRONMENT', default: 'local')));
        $appEnv = strtolower(trim((string) env('APP_ENV', default: '')));

        return 'testing' !== $environment && 'testing' !== $appEnv;
    }

    /**
     * Runs the update check (using the 24-hour file cache when fresh) and
     * formats the result as `Doctor` check rows.
     *
     * @return list<DoctorCheck>
     */
    public function checks(): array
    {
        $enabled = $this->isEnabled();

        if (! $enabled) {
            return [];
        }

        $result = $this->check();

        if (null === $result || null === $result['latest']) {
            return [['info', 'Updates', 'Could not check for updates']];
        }

        $current = ltrim(trim($this->currentVersion ?? Lapis::VERSION), characters: 'vV');
        $latest = $result['latest'];
        $checks = [
            version_compare($latest, $current, operator: '>')
                ? ['warn', 'Updates', self::PACKAGE . " {$latest} is available (running {$current}) – run composer update " . self::PACKAGE]
                : ['ok', 'Updates', self::PACKAGE . " {$current} is up to date"],
        ];

        foreach ($result['advisories'] as $advisory) {
            $affected = self::matchesConstraint($current, $advisory['affectedVersions']);

            if (! $affected) {
                continue;
            }

            $prefix = null !== $advisory['cve'] && '' !== $advisory['cve'] ? "{$advisory['cve']}: " : '';
            $suffix = null !== $advisory['link'] && '' !== $advisory['link'] ? " ({$advisory['link']})" : '';
            $checks[] = ['fail', 'Security advisory', "{$prefix}{$advisory['title']}{$suffix}"];
        }

        return $checks;
    }

    /**
     * Returns the cached or freshly fetched Packagist metadata and advisories,
     * or `null` if Packagist could not be reached or returned invalid data.
     *
     * @return CheckResult|null
     */
    public function check(): ?array
    {
        $now = now()->getTimestamp()->getSeconds();
        $cached = $this->readCache($now);

        if (null !== $cached) {
            return $cached;
        }

        $metadata = $this->getJson(self::METADATA_URL);

        /** @var mixed $packages */
        $packages = null === $metadata ? null : $metadata['packages'] ?? null;

        /** @var mixed $entries */
        $entries = is_array($packages) ? $packages[self::PACKAGE] ?? null : null;
        $latest = is_array($entries) ? self::latestStableVersion($entries) : null;

        if (null === $latest) {
            return null;
        }

        $advisoriesData = $this->getJson(self::ADVISORIES_URL);

        /** @var mixed $advisoriesMap */
        $advisoriesMap = null === $advisoriesData ? null : $advisoriesData['advisories'] ?? null;

        /** @var mixed $advisoryEntries */
        $advisoryEntries = is_array($advisoriesMap) ? $advisoriesMap[self::PACKAGE] ?? null : null;

        $result = [
            'checked_at' => $now,
            'latest' => $latest,
            'advisories' => is_array($advisoryEntries) ? self::normalizeAdvisories($advisoryEntries) : [],
        ];

        $this->writeCache($result);

        return $result;
    }

    /**
     * Picks the highest stable semver version (ignoring dev, alpha, beta, RC
     * and other pre-releases) from a Packagist v2 package list.
     *
     * @param array<array-key, mixed> $entries
     */
    public static function latestStableVersion(array $entries): ?string
    {
        $latest = null;

        /** @var mixed $entry */
        foreach ($entries as $entry) {
            if (! is_array($entry) || ! is_string($entry['version'] ?? null)) {
                continue;
            }

            $matches = [];
            $matched = 1 === preg_match('/^v?(\d+\.\d+\.\d+)$/', $entry['version'], $matches);
            $candidate = $matched ? $matches[1] ?? null : null;

            if (null === $candidate) {
                continue;
            }

            if (null === $latest || version_compare($candidate, $latest, operator: '>')) {
                $latest = $candidate;
            }
        }

        return $latest;
    }

    /**
     * Checks whether a version matches a Packagist `affectedVersions` range
     * such as `>=1.0.0,<1.2.0` or `<1.1.0|>=1.2.0,<1.2.3`.
     */
    public static function matchesConstraint(string $version, string $constraint): bool
    {
        $normalized = ltrim(trim($version), characters: 'vV');

        if ('' === $normalized || '' === trim($constraint)) {
            return false;
        }

        $branches = array_filter(explode('|', $constraint), static fn (string $part): bool => '' !== trim($part));

        foreach ($branches as $branch) {
            $clauses = array_filter(explode(',', $branch), static fn (string $part): bool => '' !== trim($part));

            if ([] === $clauses) {
                continue;
            }

            $branchMatches = true;

            foreach ($clauses as $clause) {
                $matches = [];
                $matched = 1 === preg_match('/^(>=|<=|!=|==|=|>|<)?\s*v?(\d+(?:\.\d+)*)$/', trim($clause), $matches);
                $target = $matched ? $matches[2] ?? null : null;
                $operator = match ($matches[1] ?? '') {
                    '>=' => '>=',
                    '<=' => '<=',
                    '!=' => '!=',
                    '>' => '>',
                    '<' => '<',
                    '', '=', '==' => '==',
                    default => null,
                };

                if (null === $target || null === $operator || ! version_compare($normalized, $target, $operator)) {
                    $branchMatches = false;

                    break;
                }
            }

            if ($branchMatches) {
                return true;
            }
        }

        return false;
    }

    /**
     * Performs a GET request and decodes the JSON object body, returning `null`
     * on any HTTP, transport, or JSON error.
     *
     * @return array<array-key, mixed>|null
     */
    private function getJson(string $url): ?array
    {
        $version = ltrim(trim($this->currentVersion ?? Lapis::VERSION), characters: 'vV');
        $client = $this->http ?? new Client([
            'timeout' => self::TIMEOUT,
            'connect_timeout' => self::TIMEOUT,
            'headers' => ['User-Agent' => "lapis-cms/{$version}"],
        ]);

        try {
            $response = $client->request('GET', $url, [
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::TIMEOUT,
                'headers' => ['Accept' => 'application/json'],
            ]);
            $status = $response->getStatusCode();

            if ($status >= 400) {
                return null;
            }

            /** @var mixed $decoded */
            $decoded = json_decode((string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Reads the cached check result if present, valid, and younger than `TTL`.
     *
     * @return CheckResult|null
     */
    private function readCache(int $now): ?array
    {
        $file = $this->paths->cache(self::CACHE_FILE);
        $isFile = is_file($file);

        if (! $isFile) {
            return null;
        }

        $raw = file_get_contents($file);

        if (false === $raw) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded) || ! array_key_exists('checked_at', $decoded) || ! is_int($decoded['checked_at'])) {
            return null;
        }

        $age = $now - $decoded['checked_at'];

        if ($age < 0 || $age >= self::TTL) {
            return null;
        }

        /** @var mixed $latest */
        $latest = $decoded['latest'] ?? null;

        /** @var mixed $advisories */
        $advisories = $decoded['advisories'] ?? null;

        if (null !== $latest && ! is_string($latest) || ! is_array($advisories)) {
            return null;
        }

        return [
            'checked_at' => $decoded['checked_at'],
            'latest' => $latest,
            'advisories' => self::normalizeAdvisories($advisories),
        ];
    }

    /**
     * Persists a check result to `storage/cache/update-check.json`.
     *
     * @param CheckResult $result
     */
    private function writeCache(array $result): void
    {
        $file = $this->paths->cache(self::CACHE_FILE);
        $dir = dirname($file);
        $isDir = is_dir($dir);

        if (! $isDir) {
            create_directory($dir, permissions: 0o775);
        }

        $writable = is_writable($dir);

        if (! $writable) {
            return;
        }

        try {
            $json = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return;
        }

        file_put_contents($file, $json);
    }

    /**
     * Normalizes raw advisory records into a typed list.
     *
     * @param array<array-key, mixed> $entries
     * @return list<Advisory>
     */
    private static function normalizeAdvisories(array $entries): array
    {
        $normalized = [];

        /** @var mixed $entry */
        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            /** @var mixed $title */
            $title = $entry['title'] ?? null;

            /** @var mixed $affected */
            $affected = $entry['affectedVersions'] ?? null;

            if (! is_string($title) || '' === $title || ! is_string($affected) || '' === $affected) {
                continue;
            }

            /** @var mixed $cve */
            $cve = $entry['cve'] ?? null;

            /** @var mixed $link */
            $link = $entry['link'] ?? null;

            $normalized[] = [
                'title' => $title,
                'cve' => is_string($cve) && '' !== $cve ? $cve : null,
                'affectedVersions' => $affected,
                'link' => is_string($link) && '' !== $link ? $link : null,
            ];
        }

        return $normalized;
    }
}
