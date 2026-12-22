<?php

declare(strict_types=1);

namespace Lapis\Webhooks;

use SensitiveParameter;

use function in_array;

/**
 * An endpoint that gets Lapis's events as JSON POSTs, listed in lapis.config.php:
 *
 *   webhooks: [new Webhook('https://hooks.example.com/lapis', events: ['content.published'], secret: env('WEBHOOK_SECRET'))]
 *
 * Deliveries go through the outbox (Outbox): retried with backoff, logged in lapis_outbox.
 *
 * @api
 */
final readonly class Webhook
{
    /**
     * @param list<string> $events content.published, data.changed, form.submitted, page.trashed, page.restored, or ['*'] for all
     * @param ?string $secret signs each request: X-Lapis-Signature: sha256=<HMAC of the body>
     * @param int $maxAttempts tries before a delivery is marked failed
     */
    public function __construct(
        public string $url,
        public array $events = ['*'],
        #[SensitiveParameter]
        public ?string $secret = null,
        public int $maxAttempts = Outbox::MAX_ATTEMPTS,
    ) {}

    /**
     * Whether the endpoint subscribed to the event.
     *
     * @mutation-free
     */
    public function wants(string $event): bool
    {
        return in_array('*', $this->events, strict: true) || in_array($event, $this->events, strict: true);
    }
}
