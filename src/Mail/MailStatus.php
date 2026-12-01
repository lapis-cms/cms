<?php

declare(strict_types=1);

namespace Lapis\Mail;

use Tempest\Container\Singleton;

use function rtrim;
use function Tempest\env;

/**
 * Whether Lapis may send e-mail. Features that need it (password reset)
 * only appear when it is configured in .env:
 *
 *   MAIL_SMTP_HOST=smtp.example.com   MAIL_SMTP_PORT=587
 *   MAIL_SMTP_USERNAME=…              MAIL_SMTP_PASSWORD=…
 *   MAIL_SENDER_EMAIL=hello@example.com   MAIL_SENDER_NAME="Example Ltd."
 *   BASE_URI=https://example.com      (links in e-mails are never built from the request's Host header)
 */
#[Singleton]
final class MailStatus
{
    /** Tests switch it on with LapisTestCase::fakeMail(). */
    public ?bool $override = null;

    /** Tests set the site's address with it, as mail links need one. */
    public ?string $baseUriOverride = null;

    /** Whether mail can be sent: an SMTP host, a sender and BASE_URI. */
    public function configured(): bool
    {
        return $this->override ?? (string) env('MAIL_SMTP_HOST', default: '') !== '' && (string) env('MAIL_SENDER_EMAIL', default: '') !== '' && $this->baseUri() !== '';
    }

    /** The site's address from BASE_URI, without a trailing slash ('' without one). */
    public function baseUri(): string
    {
        return rtrim($this->baseUriOverride ?? (string) env('BASE_URI', default: ''), characters: '/');
    }
}
