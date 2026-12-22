<?php

declare(strict_types=1);

namespace Lapis\Mail;

use Lapis\Auth\Role;
use Lapis\Database\Db;
use Lapis\Settings\Settings;
use Tempest\Log\Logger;
use Tempest\Mail\GenericEmail;
use Tempest\Mail\Mailer;
use Throwable;

use function filter_var;
use function htmlspecialchars;
use function implode;
use function is_string;
use function parse_url;
use function Tempest\Container\get;
use function Tempest\Intl\translate;

use const ENT_QUOTES;
use const FILTER_VALIDATE_EMAIL;
use const PHP_URL_HOST;

/**
 * Optional e-mail notification sent to active admins when an editor submits
 * drafts for review. Requires e-mail to be configured (MailStatus) and never
 * throws or blocks submission on failure.
 */
final readonly class ReviewSubmittedMail
{
    /** The site's mail status, settings (for the site name) and database (for admin addresses). */
    public function __construct(
        private MailStatus $mail,
        private Settings $settings,
        private Db $db,
    ) {}

    /** Notifies active admins that a review request was submitted; returns how many e-mails were sent. */
    public function notifyAdmins(string $authorName, string $pageTitle, ?string $pageUrl, string $note, int $excludeUserId): int
    {
        $configured = $this->mail->configured();

        if (! $configured) {
            return 0;
        }

        /** @var list<array{id: int|string, email: string}> $admins */
        $admins = $this->db->all('SELECT id, email FROM users WHERE role = ? AND disabled_at IS NULL', [Role::Admin->value]);

        if ([] === $admins) {
            return 0;
        }

        $site = $this->siteName();
        $link = $this->mail->baseUri() . ($pageUrl ?? '/');
        $sent = 0;

        foreach ($admins as $admin) {
            $isExcluded = (int) $admin['id'] === $excludeUserId;
            $validEmail = false !== filter_var($admin['email'], FILTER_VALIDATE_EMAIL);

            if ($isExcluded || ! $validEmail) {
                continue;
            }

            try {
                get(Mailer::class)->send(new GenericEmail(
                    subject: translate('lapis.mail.review_submitted_subject', site: $site, page: $pageTitle),
                    to: $admin['email'],
                    html: self::html($site, $authorName, $pageTitle, $note, $link),
                    text: self::text($site, $authorName, $pageTitle, $note, $link),
                ));
                $sent++;
            } catch (Throwable $exception) {
                get(Logger::class)->error("Review notification e-mail failed: {$exception->getMessage()}");
            }
        }

        return $sent;
    }

    /** The site's name setting, or the host of its address. */
    private function siteName(): string
    {
        /** @var mixed $name */
        $name = $this->settings->get('site_name');

        return is_string($name) && '' !== $name ? $name : (string) parse_url($this->mail->baseUri(), PHP_URL_HOST);
    }

    /** The mail's HTML body. */
    private static function html(string $site, string $authorName, string $pageTitle, string $note, string $link): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, encoding: 'UTF-8');
        $noteHtml = '' === $note
            ? ''
            : '<blockquote style="margin:16px 0;padding:10px 14px;border-left:3px solid #23398c;background:#f5f6fa;color:#1d2233">' . $e($note) . '</blockquote>';

        return (
            '<!doctype html><html><body style="font:16px/1.5 system-ui,sans-serif;color:#1d2233;max-width:520px;margin:0 auto;padding:24px">'
            . "<p>{$e(translate('lapis.mail.review_submitted_intro', author: $authorName, page: $pageTitle, site: $site))}</p>"
            . $noteHtml
            . "<p><a href=\"{$e($link)}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#23398c;color:#fff;text-decoration:none;font-weight:600\">"
            . $e(translate('lapis.mail.review_submitted_open'))
            . '</a></p></body></html>'
        );
    }

    /** The mail's plain-text body. */
    private static function text(string $site, string $authorName, string $pageTitle, string $note, string $link): string
    {
        $lines = [translate('lapis.mail.review_submitted_intro', author: $authorName, page: $pageTitle, site: $site)];

        if ('' !== $note) {
            $lines[] = '';
            $lines[] = $note;
        }

        $lines[] = '';
        $lines[] = translate('lapis.mail.review_submitted_open') . ": {$link}";

        return implode("\n", $lines);
    }
}
