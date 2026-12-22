<?php

declare(strict_types=1);

namespace Lapis\Webhooks;

use Lapis\Content\Page;
use Lapis\Events\BlocksPublished;
use Lapis\Events\DataChanged;
use Lapis\Events\FormSubmitted;
use Lapis\Events\PageRestored;
use Lapis\Events\PageTrashed;
use Lapis\LapisConfig;
use Tempest\EventBus\EventHandler;

use function gmdate;
use function Tempest\Clock\now;

/** Sends Lapis's events to the webhooks of lapis.config.php that subscribed to them. */
final readonly class WebhookEvents
{
    /** The configured webhooks and the outbox that delivers them. */
    public function __construct(
        private LapisConfig $config,
        private Outbox $outbox,
    ) {}

    /** Drafts went live. */
    #[EventHandler]
    public function published(BlocksPublished $event): void
    {
        $this->send('content.published', ['count' => $event->count, 'scopes' => $event->scopes, 'user_id' => $event->userId]);
    }

    /** A data record was created, updated, deleted, or a table reordered. */
    #[EventHandler]
    public function dataChanged(DataChanged $event): void
    {
        $this->send('data.changed', ['table' => $event->table, 'id' => $event->id, 'change' => $event->change, 'before' => $event->before, 'after' => $event->after]);
    }

    /** A visitor sent a form. */
    #[EventHandler]
    public function formSubmitted(FormSubmitted $event): void
    {
        $this->send('form.submitted', ['form' => $event->form, 'id' => $event->id, 'data' => $event->values]);
    }

    /** A page went to the trash. */
    #[EventHandler]
    public function pageTrashed(PageTrashed $event): void
    {
        $this->send('page.trashed', ['page' => self::page($event->page)]);
    }

    /** A trashed page came back. */
    #[EventHandler]
    public function pageRestored(PageRestored $event): void
    {
        $this->send('page.restored', ['page' => self::page($event->page)]);
    }

    /** @param array<string, mixed> $data */
    private function send(string $event, array $data): void
    {
        $payload = ['event' => $event, 'sent_at' => gmdate('c', now()->getTimestamp()->getSeconds()), 'data' => $data];

        foreach ($this->config->webhooks as $webhook) {
            if (! $webhook->wants($event)) {
                continue;
            }

            $this->outbox->send($event, $webhook->url, $payload, $webhook->secret, $webhook->maxAttempts);
        }
    }

    /**
     * What a receiver needs to know of a page.
     *
     * @return array{id: ?int, path: string, locale: string, title: string, type: string, status: string}
     */
    private static function page(Page $page): array
    {
        return ['id' => $page->id, 'path' => $page->path, 'locale' => $page->locale, 'title' => $page->title, 'type' => $page->type, 'status' => $page->status];
    }
}
