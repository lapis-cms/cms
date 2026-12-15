<?php

declare(strict_types=1);

namespace Lapis\Mail;

use Lapis\LapisConfig;
use Lapis\Settings\Settings;
use Lapis\Validation\ValueType;
use Lapis\View\EditorInjector;
use Tempest\Log\Logger;
use Tempest\Mail\GenericEmail;
use Tempest\Mail\Mailer;
use Throwable;

use function filter_var;
use function gmdate;
use function htmlspecialchars;
use function implode;
use function is_string;
use function parse_url;
use function Tempest\Clock\now;
use function Tempest\Container\get;
use function Tempest\env;
use function Tempest\Intl\translate;

use const ENT_QUOTES;
use const FILTER_VALIDATE_EMAIL;
use const PHP_URL_HOST;

/**
 * Security alert e-mail sent when an editor signs in from an IP address not
 * seen in their previous `auth.login` audit entries. Requires e-mail to be
 * configured (MailStatus) and never throws or blocks sign-in on failure.
 */
final readonly class NewSignInMail
{
    /** The site's mail status, settings (for the site name) and configuration. */
    public function __construct(
        private MailStatus $mail,
        private Settings $settings,
        private LapisConfig $config,
    ) {}

    /** Whether new-IP sign-in alerts can be sent (enabled in config/.env and mail configured). */
    public function enabled(): bool
    {
        return $this->config->notifyNewSignInIp && ValueType::yes(env('AUTH_NOTIFY_NEW_IP') ?? true) && $this->mail->configured();
    }

    /** Sends the alert e-mail for a sign-in from an unseen IP; false if skipped or sending failed. */
    public function send(string $email, string $ip, ?string $userAgent = null, ?int $timestamp = null): bool
    {
        $enabled = $this->enabled();
        $canSend = $enabled && '' !== $ip && 'unknown' !== $ip && false !== filter_var($email, FILTER_VALIDATE_EMAIL);

        if (! $canSend) {
            return false;
        }

        $site = $this->siteName();
        $time = gmdate('Y-m-d H:i:s', $timestamp ?? now()->getTimestamp()->getSeconds()) . ' UTC';
        $resetLink = $this->mail->baseUri() . EditorInjector::PREFIX . '/password/forgot';
        $ua = null !== $userAgent && '' !== $userAgent ? $userAgent : null;

        try {
            get(Mailer::class)->send(new GenericEmail(
                subject: translate('lapis.mail.new_sign_in_subject', site: $site),
                to: $email,
                html: self::html($site, $time, $ip, $ua, $resetLink),
                text: self::text($site, $time, $ip, $ua, $resetLink),
            ));
        } catch (Throwable $exception) {
            get(Logger::class)->error("New sign-in alert e-mail failed: {$exception->getMessage()}");

            return false;
        }

        return true;
    }

    /** The site's name setting, or the host of its address. */
    private function siteName(): string
    {
        /** @var mixed $name */
        $name = $this->settings->get('site_name');

        return is_string($name) && '' !== $name ? $name : (string) parse_url($this->mail->baseUri(), PHP_URL_HOST);
    }

    /** The mail's HTML: intro, details table, security advice, and password reset button. */
    private static function html(string $site, string $time, string $ip, ?string $userAgent, string $resetLink): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, encoding: 'UTF-8');
        $row = static fn (string $label, string $value): string => (
            '<tr><th style="text-align:left;vertical-align:top;padding:4px 12px 4px 0;color:#5b6275;font-weight:600">'
            . $e($label)
            . '</th><td style="padding:4px 0">'
            . $e($value)
            . '</td></tr>'
        );

        $rows = $row(translate('lapis.mail.new_sign_in_time'), $time) . $row(translate('lapis.mail.new_sign_in_ip'), $ip);

        if (null !== $userAgent) {
            $rows .= $row(translate('lapis.mail.new_sign_in_browser'), $userAgent);
        }

        return (
            '<!doctype html><html><body style="font:16px/1.5 system-ui,sans-serif;color:#1d2233;max-width:520px;margin:0 auto;padding:24px">'
            . "<p>{$e(translate('lapis.mail.new_sign_in_intro', site: $site))}</p>"
            . "<table style=\"border-collapse:collapse;margin:16px 0;font-size:14px\">{$rows}</table>"
            . "<p>{$e(translate('lapis.mail.new_sign_in_advice'))}</p>"
            . "<p><a href=\"{$e(
                $resetLink,
            )}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#23398c;color:#fff;text-decoration:none;font-weight:600\">"
            . $e(translate('lapis.mail.change_password'))
            . '</a></p></body></html>'
        );
    }

    /** The mail's plain-text version. */
    private static function text(string $site, string $time, string $ip, ?string $userAgent, string $resetLink): string
    {
        $lines = [
            translate('lapis.mail.new_sign_in_intro', site: $site),
            '',
            translate('lapis.mail.new_sign_in_time') . ": {$time}",
            translate('lapis.mail.new_sign_in_ip') . ": {$ip}",
        ];

        if (null !== $userAgent) {
            $lines[] = translate('lapis.mail.new_sign_in_browser') . ": {$userAgent}";
        }

        $lines[] = '';
        $lines[] = translate('lapis.mail.new_sign_in_advice');
        $lines[] = '';
        $lines[] = translate('lapis.mail.change_password') . ": {$resetLink}";

        return implode("\n", $lines);
    }
}
