<?php

declare(strict_types=1);

namespace Lapis\Forms;

use Lapis\Forms\Fields\File;
use Lapis\Mail\MailStatus;
use Lapis\Settings\Settings;
use Lapis\Webhooks\Outbox;
use Tempest\Container\Singleton;
use Tempest\Log\Logger;
use Tempest\Mail\Attachment;
use Tempest\Mail\GenericEmail;
use Tempest\Mail\Mailer;
use Throwable;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function filter_var;
use function gmdate;
use function htmlspecialchars;
use function implode;
use function is_bool;
use function is_scalar;
use function is_string;
use function parse_url;
use function Tempest\Clock\now;
use function Tempest\Container\get;
use function Tempest\defer;
use function Tempest\Intl\translate;

use const FILTER_VALIDATE_EMAIL;
use const PHP_SAPI;
use const PHP_URL_HOST;

/**
 * E-mail and webhooks for a new submission, sent after the response (the
 * visitor does not wait). E-mail only when it is configured (MailStatus).
 */
#[Singleton]
// @mago-expect lint:cyclomatic-complexity the e-mail and the webhook of a submission, built from the same values.
final readonly class FormNotifier
{
    /** The mail status, the settings (who is notified), the outbox (webhooks) and private submission files. */
    public function __construct(
        private MailStatus $mail,
        private Settings $settings,
        private Outbox $outbox,
        private SubmissionFiles $files,
    ) {}

    /** @param array<string, mixed> $values the cleaned submission */
    public function notify(Form $form, int $id, array $values): void
    {
        $send = function () use ($form, $id, $values): void {
            $this->email($form, $values);
            $this->webhooks($form, $id, $values);
        };

        // Tests and the console: right away. Web requests: after the response (Tempest's defer()).
        if (PHP_SAPI === 'cli') {
            $send();

            return;
        }

        defer($send);
    }

    /** @return list<string> */
    public function recipients(Form $form): array
    {
        $addresses = $form->notify;

        /** @var mixed $address */
        $address = null === $form->notifySetting ? null : $this->settings->get($form->notifySetting);

        if (is_string($address)) {
            $addresses[] = $address;
        }

        return array_values(array_unique(array_filter(array_map(trim(...), $addresses), static fn (string $a): bool => false !== filter_var($a, FILTER_VALIDATE_EMAIL))));
    }

    /** @param array<string, mixed> $values */
    private function email(Form $form, array $values): void
    {
        $to = $this->recipients($form);

        $unsent = [] === $to || ! $this->mail->configured();

        if ($unsent) {
            return;
        }

        $lines = [];
        $rows = '';

        foreach ($form->fields as $name => $field) {
            $value = self::text($values[$name] ?? '');
            $lines[] = "{$field->label}:\n{$value}\n";
            $rows .=
                '<tr><th style="text-align:left;vertical-align:top;padding:6px 12px 6px 0;color:#5b6275">'
                . htmlspecialchars($field->label)
                . '</th><td style="padding:6px 0;white-space:pre-wrap">'
                . htmlspecialchars($value)
                . '</td></tr>';
        }

        $site = (string) $this->settings->get('site_name', '');
        $site = '' === $site ? (string) parse_url($this->mail->baseUri(), PHP_URL_HOST) : $site;
        $emailField = $form->emailField();
        /** @var mixed $visitor */
        $visitor = null === $emailField ? null : $values[$emailField] ?? null;
        $replyTo = is_string($visitor) && false !== filter_var($visitor, FILTER_VALIDATE_EMAIL) ? $visitor : null;
        $attachments = $this->attachments($form, $values);

        try {
            get(Mailer::class)->send(new GenericEmail(
                subject: translate('lapis.forms.form_new_submission_site', form: $form->title, site: $site),
                to: $to,
                html: '<!doctype html><html><body style="font:15px/1.5 system-ui,sans-serif;color:#1d2233">'
                . '<p>'
                . translate('lapis.forms.new_submission_on_form_form', form: '<strong>' . htmlspecialchars($form->title) . '</strong>')
                . '</p>'
                . '<table style="border-collapse:collapse">'
                . $rows
                . '</table>'
                . '<p style="color:#5b6275;font-size:13px">'
                . htmlspecialchars(translate('lapis.forms.all_submissions_on_site_after'))
                . '</p></body></html>',
                text: translate('lapis.forms.new_submission_form', form: $form->title) . "\n\n" . implode("\n", $lines),
                replyTo: $replyTo,
                attachments: $attachments,
            ));
        } catch (Throwable $exception) {
            get(Logger::class)->error("Form {$form->name}: notification e-mail failed: " . $exception->getMessage());
        }
    }

    /**
     * Attachments for File fields with attach: true.
     *
     * @param array<string, mixed> $values
     * @return list<Attachment>
     */
    private function attachments(Form $form, array $values): array
    {
        $attachments = [];

        foreach ($form->fields as $name => $field) {
            if (! $field instanceof File || ! $field->attach) {
                continue;
            }

            $meta = SubmissionFiles::metadata($values[$name] ?? null);

            if (null === $meta) {
                continue;
            }

            $path = $this->files->resolve($meta['stored']);

            if (null !== $path) {
                $attachments[] = Attachment::fromFilesystem($path, name: $meta['original'], contentType: $meta['mime']);
            }
        }

        return $attachments;
    }

    /** A submitted value as the e-mail shows it. */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? translate('lapis.common.yes') : translate('lapis.common.no');
        }

        $meta = SubmissionFiles::metadata($value);

        if (null !== $meta) {
            return $meta['original'] . ' (' . SubmissionFiles::formatSize($meta['size']) . ')';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Through the outbox: tried at once, retried with backoff when it fails, logged (webhooks:list).
     *
     * @param array<string, mixed> $values
     */
    private function webhooks(Form $form, int $id, array $values): void
    {
        foreach ($form->webhooks as $url) {
            // notify() already runs after the response: the first try happens here, not deferred again.
            $this->outbox->attempt($this->outbox->enqueue('form.submitted', $url, [
                'form' => $form->name,
                'id' => $id,
                'submitted_at' => gmdate('c', now()->getTimestamp()->getSeconds()),
                'data' => $values,
            ]));
        }
    }
}
