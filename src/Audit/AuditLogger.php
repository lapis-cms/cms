<?php

declare(strict_types=1);

namespace Lapis\Audit;

use Lapis\Database\Db;
use Lapis\Events\BlocksPublished;
use Lapis\Events\DataChanged;
use Lapis\Events\DraftsDiscarded;
use Lapis\Events\MediaDeleted;
use Lapis\Events\MediaReplaced;
use Lapis\Events\MediaUploaded;
use Lapis\Events\PageCreated;
use Lapis\Events\PageDeleted;
use Lapis\Events\PageRestored;
use Lapis\Events\PageTrashed;
use Lapis\Events\PageUpdated;
use Lapis\Events\SettingsSaved;
use Lapis\Events\SignedIn;
use Lapis\Events\UserChanged;
use Lapis\Support\Value;
use Tempest\EventBus\EventHandler;

use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function implode;
use function str_starts_with;
use function substr;
use function Tempest\Intl\translate;

/** Writes Lapis events into the audit log. Block drafts are not logged: publishing is. */
// @mago-expect lint:too-many-methods one small handler per Lapis event, which is what an event subscriber is.
final readonly class AuditLogger
{
    /** The log written to, and the database the old page values are read from. */
    public function __construct(
        private AuditLog $log,
        private Db $db,
    ) {}

    /** Publishing: how many blocks, and on which pages. */
    #[EventHandler]
    public function published(BlocksPublished $event): void
    {
        [$subject, $url] = $this->pages($event->scopes);
        $this->log->record('published', $subject, $url, ['blocks' => $event->count, 'scopes' => $event->scopes], $event->userId);
    }

    /** Discarding drafts: how many blocks, and on which pages. */
    #[EventHandler]
    public function discarded(DraftsDiscarded $event): void
    {
        [$subject, $url] = $this->pages($event->scopes);
        $this->log->record('discarded', $subject, $url, ['blocks' => $event->count, 'scopes' => $event->scopes], $event->userId);
    }

    /** A new page, with its type. */
    #[EventHandler]
    public function pageCreated(PageCreated $event): void
    {
        $this->log->record('page.created', $event->page->title, $event->page->url(), ['type' => $event->page->type]);
    }

    /** A page's changed fields, old and new. */
    #[EventHandler]
    public function pageUpdated(PageUpdated $event): void
    {
        $changes = [];

        foreach (['title', 'path', 'type', 'status', 'description'] as $field) {
            if ($event->before->{$field} === $event->page->{$field}) {
                continue;
            }

            $changes[$field] = ['from' => $event->before->{$field}, 'to' => $event->page->{$field}];
        }

        if ($event->before->meta !== $event->page->meta) {
            $changes['meta'] = array_keys(array_diff_assoc(
                array_map('json_encode', $event->page->meta),
                array_map('json_encode', $event->before->meta),
            ) + array_diff_key($event->before->meta, $event->page->meta));
        }

        // Sort order alone (menu reordering) is not worth a line.
        if ([] !== $changes) {
            $this->log->record('page.updated', $event->page->title, $event->page->url(), $changes);
        }
    }

    /** A page moved to the trash, with its path and who deleted it. */
    #[EventHandler]
    public function pageTrashed(PageTrashed $event): void
    {
        $this->log->record('page.trashed', $event->page->title, null, ['path' => "/{$event->page->path}"], $event->page->deletedBy);
    }

    /** A trashed page restored back into active pages. */
    #[EventHandler]
    public function pageRestored(PageRestored $event): void
    {
        $this->log->record('page.restored', $event->page->title, $event->page->url(), ['path' => "/{$event->page->path}"]);
    }

    /** A deleted page, with the path it had. */
    #[EventHandler]
    public function pageDeleted(PageDeleted $event): void
    {
        $this->log->record('page.deleted', $event->page->title, null, ['path' => "/{$event->page->path}"]);
    }

    /** Saved settings: which keys. */
    #[EventHandler]
    public function settingsSaved(SettingsSaved $event): void
    {
        if ([] === $event->keys) {
            return;
        }

        $this->log->record('settings.saved', implode(', ', $event->keys), null, ['keys' => $event->keys]);
    }

    /** An uploaded file. */
    #[EventHandler]
    public function uploaded(MediaUploaded $event): void
    {
        $this->log->record('media.uploaded', $event->file['name'], $event->file['url']);
    }

    /** A file replaced in place. */
    #[EventHandler]
    public function mediaReplaced(MediaReplaced $event): void
    {
        $url = Value::text($event->file['url'] ?? '');
        $this->log->record('media.replaced', Value::text($event->file['name'] ?? ''), '' === $url ? null : $url);
    }

    /** A deleted file. */
    #[EventHandler]
    public function mediaDeleted(MediaDeleted $event): void
    {
        $this->log->record('media.deleted', Value::text($event->file['name'] ?? ''));
    }

    /** A data record created, changed or deleted. */
    #[EventHandler]
    public function dataChanged(DataChanged $event): void
    {
        $this->log->record("data.{$event->change}", $event->table, null, array_filter(['table' => $event->table, 'id' => $event->id]));
    }

    /** A user invited, changed, disabled or removed. */
    #[EventHandler]
    public function userChanged(UserChanged $event): void
    {
        $this->log->record("user.{$event->change}", $event->email, null, array_filter(['detail' => $event->detail]));
    }

    /** A sign-in. */
    #[EventHandler]
    public function signedIn(SignedIn $event): void
    {
        $this->log->record('signed_in', $event->email, null, [], $event->userId);
    }

    /**
     * Titles and the first URL of the pages behind block scopes.
     *
     * @param list<string> $scopes
     * @return array{0: string, 1: ?string}
     */
    private function pages(array $scopes): array
    {
        $titles = [];
        $url = null;

        foreach ($scopes as $scope) {
            [$title, $path] = $this->page($scope);

            if (null !== $title) {
                $titles[] = $title;
                $url ??= $path;
            }
        }

        return [implode(', ', array_unique($titles)), $url];
    }

    /**
     * The title and URL of the page behind a block scope: the global one has no URL, a deleted page neither.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function page(string $scope): array
    {
        if ('global' === $scope) {
            return [translate('lapis.common.every_page'), null];
        }

        $path = substr($scope, offset: 5);

        if (str_starts_with($scope, 'path:')) {
            return ["/{$path}", "/{$path}"];
        }

        /** @var array{title: string, path: string}|null $page */
        $page = str_starts_with($scope, 'page:') ? $this->db->first('SELECT title, path FROM pages WHERE id = ?', [(int) $path]) : null;

        return null === $page ? [null, null] : [$page['title'], "/{$page['path']}"];
    }
}
