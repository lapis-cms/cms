<?php

declare(strict_types=1);

namespace Lapis;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function explode;
use function filter_var;
use function is_int;
use function is_string;
use function parse_url;
use function preg_match;
use function Tempest\env;
use function trim;

use const FILTER_VALIDATE_EMAIL;
use const FILTER_VALIDATE_URL;
use const PHP_URL_HOST;

/**
 * Notifications when an unhandled error (5xx / exception) or a failed daily backup occurs:
 *
 *   errorNotifications: ErrorNotifications::fromEnv()
 *   errorNotifications: new ErrorNotifications(to: 'ops@example.com', webhook: 'https://hooks.slack.com/…', cooldown: 900)
 *   errorNotifications: false
 *
 * By default (null in lapis.config.php), reads ERROR_NOTIFY_TO, ERROR_NOTIFY_WEBHOOK
 * and ERROR_NOTIFY_COOLDOWN from .env. Without a recipient or webhook it stays off.
 *
 * @api
 */
// @mago-expect lint:cyclomatic-complexity validates and normalizes recipient e-mails, webhook URL, and cooldown from PHP and .env.
final readonly class ErrorNotifications
{
    /** Default minimum seconds between notifications for the same error fingerprint (15 minutes). */
    public const int DEFAULT_COOLDOWN = 900;

    /**
     * Normalized recipient e-mail addresses.
     *
     * @var list<string>
     */
    public array $to;

    /** Normalized webhook URL, or null when disabled. */
    public ?string $webhook;

    /** Cooldown window in seconds per error fingerprint (0 disables throttling). */
    public int $cooldown;

    /**
     * @param string|list<mixed> $to e-mail address, comma-separated addresses, or list of addresses
     * @param string|null $webhook http(s) URL receiving JSON payloads on errors
     * @param int $cooldown minimum seconds between alerts for the same fingerprint (0 = no throttling)
     */
    public function __construct(
        string|array $to = [],
        ?string $webhook = null,
        int $cooldown = self::DEFAULT_COOLDOWN,
    ) {
        $this->to = self::parseRecipients($to);
        $this->webhook = self::parseWebhook($webhook);

        if ($cooldown < 0) {
            throw new SiteCodeWasInvalid("Error notification cooldown must be 0 or greater, got {$cooldown}.");
        }

        $this->cooldown = $cooldown;
    }

    /** Resolves effective settings from LapisConfig: disabled when false, or from .env when null. */
    public static function resolve(self|false|null $configured): self
    {
        if (false === $configured) {
            return new self();
        }

        return $configured ?? self::fromEnv();
    }

    /** Reads ERROR_NOTIFY_TO, ERROR_NOTIFY_WEBHOOK and ERROR_NOTIFY_COOLDOWN from .env and validates them. */
    public static function fromEnv(
        string $toIn = 'ERROR_NOTIFY_TO',
        string $webhookIn = 'ERROR_NOTIFY_WEBHOOK',
        string $cooldownIn = 'ERROR_NOTIFY_COOLDOWN',
    ): self {
        /** @var mixed $rawTo */
        $rawTo = env($toIn);
        /** @var mixed $rawWebhook */
        $rawWebhook = env($webhookIn);
        /** @var mixed $rawCooldown */
        $rawCooldown = env($cooldownIn);

        if (null !== $rawTo && ! is_string($rawTo)) {
            throw new SiteCodeWasInvalid("{$toIn} must be an e-mail address or comma-separated list of e-mail addresses.");
        }

        if (null !== $rawWebhook && ! is_string($rawWebhook)) {
            throw new SiteCodeWasInvalid("{$webhookIn} must be a valid http(s) URL.");
        }

        $validCooldown = null === $rawCooldown || (is_int($rawCooldown) ? $rawCooldown >= 0 : is_string($rawCooldown) && 1 === preg_match('/^\d+$/', trim($rawCooldown)));

        if (! $validCooldown) {
            throw new SiteCodeWasInvalid("{$cooldownIn} must be a non-negative integer of seconds.");
        }

        $cooldown = null === $rawCooldown ? self::DEFAULT_COOLDOWN : (int) trim((string) $rawCooldown);

        return new self(to: $rawTo ?? [], webhook: $rawWebhook, cooldown: $cooldown);
    }

    /**
     * Whether at least one delivery target (e-mail or webhook) is configured.
     *
     * @mutation-free
     */
    public function enabled(): bool
    {
        return [] !== $this->to || null !== $this->webhook;
    }

    /**
     * @param string|list<mixed> $to
     *
     * @return list<string>
     */
    private static function parseRecipients(string|array $to): array
    {
        $items = is_string($to) ? array_filter(array_map(trim(...), explode(',', $to)), static fn (string $v): bool => '' !== $v) : $to;
        $emails = [];

        /** @var mixed $item */
        foreach ($items as $item) {
            $address = is_string($item) ? trim($item) : '';

            if ('' === $address || false === filter_var($address, FILTER_VALIDATE_EMAIL)) {
                $shown = is_string($item) ? $address : '(non-string)';

                throw new SiteCodeWasInvalid("Invalid error notification e-mail address: {$shown}");
            }

            $emails[] = $address;
        }

        return array_values(array_unique($emails));
    }

    /** Validates and normalizes the optional webhook URL. */
    private static function parseWebhook(?string $webhook): ?string
    {
        $url = trim((string) $webhook);

        if ('' === $url) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        $valid = 1 !== preg_match('/[\x00-\x1f\x7f]/', $url) && 1 === preg_match('#^https?://#i', $url) && false !== filter_var($url, FILTER_VALIDATE_URL) && is_string($host);

        if (! $valid) {
            throw new SiteCodeWasInvalid("Error notification webhook must be a valid http(s) URL: {$url}");
        }

        return $url;
    }
}
