<?php

declare(strict_types=1);

namespace Lapis\Auth;

use Lapis\Events\PasswordResetRequested;
use Lapis\Mail\MailStatus;
use Lapis\Settings\Settings;
use Lapis\View\EditorInjector;
use Tempest\Log\Logger;
use Tempest\Mail\GenericEmail;
use Tempest\Mail\Mailer;
use Throwable;

use function htmlspecialchars;
use function is_string;
use function mb_strtolower;
use function parse_url;
use function rawurlencode;
use function Tempest\Container\get;
use function Tempest\EventBus\event;
use function Tempest\Intl\translate;
use function trim;

use const ENT_QUOTES;
use const PHP_URL_HOST;

/** The e-mail with a link to set a password: a reset link, or the invitation of a new account. */
final readonly class PasswordResetMail
{
    /** The site's address, the reset links, the site's name (a setting) and the mailer. */
    public function __construct(
        private MailStatus $mail,
        private PasswordReset $resets,
        private Settings $settings,
        private Mailer $mailer,
    ) {}

    /** A link to set a new password. False when no link was made (unknown or disabled account, limits) or sending failed. */
    public function reset(string $email, string $ip): bool
    {
        event(new PasswordResetRequested(mb_strtolower(trim($email)), $ip));

        return $this->send($email, $ip, 'lapis.http.password_reset_site', 'lapis.http.asked_password_reset_on_site');
    }

    /** The invitation of a new account: a link to set its first password. False as for reset(). */
    public function invite(string $email, string $ip): bool
    {
        return $this->send($email, $ip, 'lapis.http.invitation_site', 'lapis.http.have_been_invited_edit_site');
    }

    /** Makes the link and sends it, with the subject and the opening sentence given by their text keys. */
    private function send(string $email, string $ip, string $subject, string $intro): bool
    {
        $created = $this->resets->create($email, $ip);

        if (null === $created) {
            return false;
        }

        [$token, $user] = $created;
        $link = $this->mail->baseUri() . EditorInjector::PREFIX . '/password/reset?token=' . rawurlencode($token);
        $site = $this->siteName();
        $intro = translate($intro, site: $site);

        try {
            $this->mailer->send(new GenericEmail(
                subject: translate($subject, site: $site),
                to: $user['email'],
                html: self::html($link, $intro),
                text: $intro . "\n\n" . translate('lapis.http.set_new_password_valid_one') . "\n{$link}\n\n" . translate('lapis.http.if_did_not_ask_ignore'),
            ));
        } catch (Throwable $exception) {
            // Same answer either way (no account probing), but keep a trace for the site owner.
            get(Logger::class)->error("Password e-mail failed: {$exception->getMessage()}");

            return false;
        }

        return true;
    }

    /** The site's name setting, or the host of its address. */
    private function siteName(): string
    {
        /** @var mixed $name a setting: text, or whatever is stored */
        $name = $this->settings->get('site_name');

        return is_string($name) && '' !== $name ? $name : (string) parse_url($this->mail->baseUri(), PHP_URL_HOST);
    }

    /** The mail's HTML: the sentence, a button with the link, and the note on its hour. */
    private static function html(string $link, string $intro): string
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, encoding: 'UTF-8');

        return (
            '<!doctype html><html><body style="font:16px/1.5 system-ui,sans-serif;color:#1d2233;max-width:520px;margin:0 auto;padding:24px">'
            . "<p>{$e($intro)}</p>"
            . "<p><a href=\"{$e($link)}\" style=\"display:inline-block;padding:10px 18px;border-radius:8px;background:#23398c;color:#fff;text-decoration:none;font-weight:600\">"
            . $e(translate('lapis.http.set_new_password'))
            . '</a></p>'
            . '<p style="color:#5b6275;font-size:14px">'
            . $e(translate('lapis.http.link_valid_one_hour_can'))
            . ' '
            . $e(translate('lapis.http.if_did_not_ask_ignore'))
            . '</p></body></html>'
        );
    }
}
