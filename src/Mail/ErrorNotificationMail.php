<?php

declare(strict_types=1);

namespace Lapis\Mail;

use Tempest\Mail\GenericEmail;

use function array_filter;
use function array_map;
use function htmlspecialchars;
use function implode;
use function preg_replace;
use function str_contains;
use function strrchr;
use function substr;
use function Tempest\Intl\translate;

use const ENT_QUOTES;

/**
 * Plain and HTML notification e-mail for unhandled errors and failed daily backups.
 *
 * @internal
 */
final class ErrorNotificationMail
{
    /**
     * Builds the notification e-mail for an error or failed backup payload.
     *
     * @param non-empty-list<string>|list<string> $to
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
    public static function build(array $to, array $payload): GenericEmail
    {
        $site = self::oneLine($payload['site']);
        $shortException = self::oneLine(self::shortName($payload['exception']));
        $backupFailed = 'backup.failed' === $payload['event'];

        $subject = self::oneLine(
            $backupFailed
                ? translate('lapis.notifications.backup_failed_subject', site: $site)
                : translate('lapis.notifications.error_subject', site: $site, exception: $shortException),
        );

        $heading = translate($backupFailed ? 'lapis.notifications.backup_failed_heading' : 'lapis.notifications.error_heading', site: $site);
        $footer = translate('lapis.notifications.check_logs');

        /** @var list<array{0: string, 1: string}> $fields */
        $fields = array_filter(
            [
                [translate('lapis.notifications.exception'), $payload['exception']],
                [translate('lapis.notifications.message'), $payload['message']],
                [translate('lapis.notifications.location'), "{$payload['file']}:{$payload['line']}"],
                null === $payload['url'] ? null : [translate('lapis.notifications.url'), $payload['url']],
                [translate('lapis.notifications.time_utc'), $payload['timestamp']],
            ],
            /** @param array{0: string, 1: string}|null $row */
            static fn (?array $row): bool => null !== $row,
        );

        $lines = array_map(
            /** @param array{0: string, 1: string} $row */
            static fn (array $row): string => "{$row[0]}: {$row[1]}",
            $fields,
        );
        $rows = implode('', array_map(
            /** @param array{0: string, 1: string} $row */
            static fn (array $row): string => (
                '<tr><th style="text-align:left;vertical-align:top;padding:6px 12px 6px 0;color:#5b6275">'
                . self::e($row[0])
                . '</th><td style="padding:6px 0;white-space:pre-wrap">'
                . self::e($row[1])
                . '</td></tr>'
            ),
            $fields,
        ));

        return new GenericEmail(
            subject: $subject,
            to: $to,
            html: '<!doctype html><html><body style="font:15px/1.5 system-ui,sans-serif;color:#1d2233">'
            . '<p>'
            . self::e($heading)
            . '</p>'
            . '<table style="border-collapse:collapse">'
            . $rows
            . '</table>'
            . '<p style="color:#5b6275;font-size:13px">'
            . self::e($footer)
            . '</p></body></html>',
            text: "{$heading}\n\n" . implode("\n", $lines) . "\n\n{$footer}",
        );
    }

    /** Short class name (after the last backslash) for concise subjects and summaries. */
    public static function shortName(string $class): string
    {
        if (! str_contains($class, '\\')) {
            return $class;
        }

        $tail = strrchr($class, needle: '\\');

        return false === $tail ? $class : substr($tail, offset: 1);
    }

    /** Escapes text for HTML output. */
    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES, encoding: 'UTF-8');
    }

    /** Collapses newlines so header values stay single-line. */
    private static function oneLine(string $value): string
    {
        return (string) preg_replace('/[\r\n]+/', replacement: ' ', subject: $value);
    }
}
