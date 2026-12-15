<?php

declare(strict_types=1);

namespace Lapis\Support;

use ErrorException;
use Lapis\Assets\HttpFetcher;
use Lapis\Database\RateLimiter;
use Lapis\ErrorNotifications;
use Lapis\Mail\ErrorNotificationMail;
use Lapis\Mail\MailStatus;
use Lapis\Middleware\Maintenance;
use Lapis\Paths;
use Lapis\Settings\Settings;
use Tempest\Auth\Exceptions\AccessWasDenied;
use Tempest\Container\Container;
use Tempest\Container\Singleton;
use Tempest\Http\HttpRequestFailed;
use Tempest\Http\Request;
use Tempest\Http\Status;
use Tempest\Log\Logger;
use Tempest\Mail\Mailer;
use Tempest\Validation\Exceptions\ValidationFailed;
use Throwable;

use function file_get_contents;
use function file_put_contents;
use function gmdate;
use function hash;
use function intdiv;
use function is_dir;
use function is_file;
use function is_string;
use function ltrim;
use function mb_strlen;
use function mb_substr;
use function mkdir;
use function parse_url;
use function preg_replace;
use function sprintf;
use function str_starts_with;
use function strlen;
use function substr;
use function Tempest\Clock\now;
use function Tempest\defer;
use function trim;

use const E_DEPRECATED;
use const E_NOTICE;
use const E_USER_DEPRECATED;
use const E_USER_NOTICE;
use const LOCK_EX;
use const PHP_SAPI;
use const PHP_URL_HOST;

/**
 * Sends throttled e-mail and webhook alerts on unhandled 5xx/exceptions and failed daily backups.
 *
 * Delivery failures and internal rate-limiter errors are caught and logged safely so error
 * reporting never throws recursively or breaks HTTP responses or CLI exit codes.
 *
 * @internal
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity,kan-defect,too-many-methods cohesive notification pipeline: filtering, throttling with DB-outage fallback, secret redaction, mail and webhook dispatch.
final readonly class ErrorNotifier
{
    /** Key prefix inside RateLimiter (`rate_limits` table). */
    private const string LIMITER_PREFIX = 'err_notify|';

    /** Maximum message length included in alert payloads. */
    private const int MAX_MESSAGE_LENGTH = 1000;

    /** Non-fatal PHP error severities that stay in logs without paging alerts. */
    private const int IGNORED_PHP_SEVERITIES = E_NOTICE | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED;

    /** The container (resolves dynamic/test-swapped services), site paths, and mail status. */
    public function __construct(
        private Container $container,
        private Paths $paths,
        private MailStatus $mail,
    ) {}

    /** Notifies configured channels about an unhandled exception or 5xx error, throttled per fingerprint. */
    public function notifyException(Throwable $throwable): void
    {
        try {
            $ignored = $this->shouldIgnoreException($throwable);

            if ($ignored) {
                return;
            }

            $file = $this->relativeFile($throwable->getFile());
            $fingerprint = $throwable instanceof HttpRequestFailed
                ? sprintf('http|%d|%s|%d', $throwable->status->value, $file, $throwable->getLine())
                : sprintf('exception|%s|%s|%d', $throwable::class, $file, $throwable->getLine());

            $this->notify('error', $fingerprint, $throwable, $this->requestUrl());
        } catch (Throwable) {
            // @mago-expect lint:no-empty-catch-clause notification failures must never throw during exception handling.
        }
    }

    /** Logs and notifies configured channels that the scheduled daily backup failed. */
    public function notifyBackupFailed(Throwable $exception): void
    {
        try {
            $message = $this->safeMessage($exception);
            $this->logError("Daily backup failed: {$message}");
            $this->notify('backup.failed', 'backup:failed', $exception, url: null);
        } catch (Throwable) {
            // @mago-expect lint:no-empty-catch-clause notification failures must never mask backup exit code.
        }
    }

    /**
     * @param 'error'|'backup.failed' $event
     */
    private function notify(string $event, string $fingerprint, Throwable $throwable, ?string $url): void
    {
        $hasConfig = $this->container->has(ErrorNotifications::class);
        $config = $hasConfig
            ? $this->container->get(ErrorNotifications::class)
            : ErrorNotifications::fromEnv();

        if (! $config->enabled()) {
            return;
        }

        $sendMail = [] !== $config->to && $this->mail->configured();
        $sendWebhook = null !== $config->webhook;

        if (! $sendMail && ! $sendWebhook) {
            return;
        }

        $allowed = $this->allow($fingerprint, $config->cooldown);

        if (! $allowed) {
            return;
        }

        $payload = $this->buildPayload($event, $throwable, $url);
        $webhookUrl = $config->webhook;

        $send = function () use ($config, $payload, $sendMail, $sendWebhook, $webhookUrl): void {
            if ($sendMail) {
                $this->sendEmail($config->to, $payload);
            }

            if ($sendWebhook && null !== $webhookUrl) {
                $this->sendWebhook($webhookUrl, $payload);
            }
        };

        // Tests and console commands send immediately; web requests defer until after response flush.
        if (PHP_SAPI === 'cli') {
            $send();

            return;
        }

        defer($send);
    }

    /** Whether an exception represents a client error, maintenance 503, or PHP notice/deprecation. */
    private function shouldIgnoreException(Throwable $throwable): bool
    {
        if ($throwable instanceof ValidationFailed || $throwable instanceof AccessWasDenied) {
            return true;
        }

        if ($throwable instanceof HttpRequestFailed) {
            $clientError = $throwable->status->isClientError();

            if ($clientError) {
                return true;
            }

            // Intentional `./lapis down` maintenance responses must not trigger outage alerts.
            $isMaintenanceFlag = is_file($this->paths->storage(Maintenance::FLAG));

            if (Status::SERVICE_UNAVAILABLE === $throwable->status && null !== $throwable->cause && $isMaintenanceFlag) {
                return true;
            }
        }

        if ($throwable instanceof ErrorException) {
            return 0 === ($throwable->getSeverity() & ~self::IGNORED_PHP_SEVERITIES);
        }

        return false;
    }

    /** Fixed-window cooldown check using RateLimiter, falling back to a cache stamp if DB is down. */
    private function allow(string $fingerprint, int $cooldown): bool
    {
        if (0 === $cooldown) {
            return true;
        }

        $hash = hash('sha256', $fingerprint);
        $key = self::LIMITER_PREFIX . $hash;

        try {
            return 1 === $this->container->get(RateLimiter::class)->hit($key, $cooldown)['hits'];
        } catch (Throwable $exception) {
            $this->logError('Error notification rate limiter unavailable: ' . self::redactSecrets($exception->getMessage()));

            return $this->fileCooldownAllowed($hash, $cooldown);
        }
    }

    /** File-based fallback window when the database itself is unreachable. */
    private function fileCooldownAllowed(string $hash, int $cooldown): bool
    {
        try {
            $now = now()->getTimestamp()->getSeconds();
            $bucket = (string) (intdiv($now, $cooldown) * $cooldown);
            $dir = $this->paths->cache('error-notify');
            $stamp = "{$dir}/{$hash}.stamp";

            $isFile = is_file($stamp);
            $sameBucket = $isFile && trim((string) file_get_contents($stamp)) === $bucket;

            if ($sameBucket) {
                return false;
            }

            $isDir = is_dir($dir);

            if (! $isDir) {
                mkdir($dir, permissions: 0o775, recursive: true);
            }

            file_put_contents($stamp, $bucket, LOCK_EX);

            return true;
        } catch (Throwable) {
            // If even cache storage fails, attempt delivery rather than silently dropping the outage alert.
            return true;
        }
    }

    /**
     * @param 'error'|'backup.failed' $event
     *
     * @return array{
     *     event: 'error'|'backup.failed',
     *     site: string,
     *     url: ?string,
     *     exception: string,
     *     message: string,
     *     file: string,
     *     line: int,
     *     timestamp: string,
     *     text: string,
     * }
     */
    private function buildPayload(string $event, Throwable $throwable, ?string $url): array
    {
        $site = $this->siteName();
        $exception = $throwable::class;
        $message = $this->safeMessage($throwable);
        $file = $this->relativeFile($throwable->getFile());
        $line = $throwable->getLine();
        $timestamp = gmdate('c', now()->getTimestamp()->getSeconds());
        $shortException = ErrorNotificationMail::shortName($exception);

        $text = match ($event) {
            'backup.failed' => "[{$site}] Daily backup failed: {$shortException}: {$message} ({$file}:{$line})",
            default => null === $url
                ? "[{$site}] Error: {$shortException}: {$message} ({$file}:{$line})"
                : "[{$site}] Error ({$url}): {$shortException}: {$message} ({$file}:{$line})",
        };

        return [
            'event' => $event,
            'site' => $site,
            'url' => $url,
            'exception' => $exception,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'timestamp' => $timestamp,
            'text' => $text,
        ];
    }

    /**
     * @param list<string> $to
     * @param array{
     *     event: 'error'|'backup.failed',
     *     site: string,
     *     url: ?string,
     *     exception: string,
     *     message: string,
     *     file: string,
     *     line: int,
     *     timestamp: string,
     *     text: string,
     * } $payload
     */
    private function sendEmail(array $to, array $payload): void
    {
        try {
            $this->container->get(Mailer::class)->send(ErrorNotificationMail::build($to, $payload));
        } catch (Throwable $exception) {
            $this->logError('Error notification e-mail failed: ' . self::redactSecrets($exception->getMessage()));
        }
    }

    /**
     * @param array{
     *     event: 'error'|'backup.failed',
     *     site: string,
     *     url: ?string,
     *     exception: string,
     *     message: string,
     *     file: string,
     *     line: int,
     *     timestamp: string,
     *     text: string,
     * } $payload
     */
    private function sendWebhook(string $url, array $payload): void
    {
        try {
            $result = $this->container->get(HttpFetcher::class)->postJson($url, $payload);

            if (! $result->ok()) {
                $host = parse_url($url, PHP_URL_HOST);
                $target = is_string($host) ? $host : 'webhook';
                $this->logError("Error notification webhook ({$target}) answered {$result->status}");
            }
        } catch (Throwable $exception) {
            $this->logError('Error notification webhook failed: ' . self::redactSecrets($exception->getMessage()));
        }
    }

    /** Site display name from settings, falling back safely to BASE_URI host if the DB is unavailable. */
    private function siteName(): string
    {
        try {
            /** @var mixed $name */
            $name = $this->container->get(Settings::class)->get('site_name');

            if (is_string($name) && '' !== trim($name)) {
                return trim($name);
            }
        } catch (Throwable) {
            // @mago-expect lint:no-empty-catch-clause database may be unreachable during an outage; fall back to BASE_URI host.
        }

        $host = parse_url($this->mail->baseUri(), PHP_URL_HOST);

        return is_string($host) ? $host : 'Lapis';
    }

    /** Clean request URL (scheme/host + path only, never query strings or headers). */
    private function requestUrl(): ?string
    {
        $hasRequest = $this->container->has(Request::class);

        if (! $hasRequest) {
            return null;
        }

        try {
            $request = $this->container->get(Request::class);
        } catch (Throwable) {
            return null;
        }

        $path = '/' . ltrim($request->path, characters: '/');
        $base = $this->mail->baseUri();

        return '' === $base ? $path : $base . $path;
    }

    /** Path relative to the site root when inside it, keeping server paths tidy. */
    private function relativeFile(string $file): string
    {
        $prefix = "{$this->paths->root}/";

        return str_starts_with($file, $prefix) ? substr($file, strlen($prefix)) : $file;
    }

    /** Readable, secret-scrubbed, length-bounded message. */
    private function safeMessage(Throwable $throwable): string
    {
        $raw = trim($throwable->getMessage());

        if ('' === $raw && $throwable instanceof HttpRequestFailed) {
            $raw = sprintf('HTTP %d %s', $throwable->status->value, $throwable->status->description());
        }

        if ('' === $raw) {
            return '(no message)';
        }

        $clean = self::redactSecrets($raw);

        if (mb_strlen($clean) > self::MAX_MESSAGE_LENGTH) {
            return mb_substr($clean, start: 0, length: self::MAX_MESSAGE_LENGTH - 3) . '...';
        }

        return $clean;
    }

    /** Scrubs embedded URL credentials, sensitive query values, and bearer tokens from text. */
    private static function redactSecrets(string $text): string
    {
        $redacted = (string) preg_replace('#([a-z][a-z0-9+.-]*://)[^:@/\s]+:[^@/\s]+@#i', replacement: '$1***:***@', subject: $text);
        $redacted = (string) preg_replace(
            '/([?&](?:token|secret|key|api_key|apikey|password|passwd|auth|signature|sig)=)[^&\s"\'<>]+/i',
            replacement: '$1***',
            subject: $redacted,
        );

        return (string) preg_replace('/(Bearer\s+)[A-Za-z0-9._~+\/=-]+/i', replacement: '$1***', subject: $redacted);
    }

    /** Logs safely without ever propagating logging errors. */
    private function logError(string $message): void
    {
        try {
            $this->container->get(Logger::class)->error($message);
        } catch (Throwable) {
            // @mago-expect lint:no-empty-catch-clause logging failure must never crash notification path.
        }
    }
}
