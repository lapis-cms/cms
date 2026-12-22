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
use Lapis\Events\PasswordResetCompleted;
use Lapis\Events\PasswordResetRequested;
use Lapis\Events\ReviewApproved;
use Lapis\Events\ReviewRejected;
use Lapis\Events\ReviewSubmitted;
use Lapis\Events\SettingsSaved;
use Lapis\Events\SignedIn;
use Lapis\Events\SignedOut;
use Lapis\Events\SignInFailed;
use Lapis\Events\SignInLockedOut;
use Lapis\Events\UserChanged;
use Lapis\Mail\NewSignInMail;
use Lapis\Support\Value;
use Tempest\EventBus\EventHandler;

use function array_diff_assoc;
use function array_diff_key;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function implode;
use function mb_scrub;
use function mb_strlen;
use function mb_substr;
use function preg_replace;
use function str_starts_with;
use function strip_tags;
use function substr;
use function Tempest\Intl\translate;
use function trim;

/** Writes Lapis events into the audit log. Block drafts are not logged: publishing is. */
// @mago-expect lint:too-many-methods,cyclomatic-complexity one small handler per Lapis event, which is what an event subscriber is.
final readonly class AuditLogger
{
    /** The log written to, the database the old page values are read from, and the new-IP alert mailer. */
    public function __construct(
        private AuditLog $log,
        private Db $db,
        private NewSignInMail $newSignInMail,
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

    /** A review request submitted by an editor. */
    #[EventHandler]
    public function reviewSubmitted(ReviewSubmitted $event): void
    {
        [$subject, $url] = $this->page($event->scope);
        $detail = array_filter(['scope' => $event->scope, 'note' => $event->note], static fn (string $v): bool => '' !== $v);
        $this->log->record('review.submitted', $subject ?? $event->scope, $url, $detail, $event->submittedBy);
    }

    /** A review request approved by an admin. */
    #[EventHandler]
    public function reviewApproved(ReviewApproved $event): void
    {
        [$subject, $url] = $this->page($event->scope);
        $detail = array_filter(
            ['scope' => $event->scope, 'note' => $event->note, 'published' => $event->published],
            static fn (int|string $v): bool => '' !== $v,
        );
        $this->log->record('review.approved', $subject ?? $event->scope, $url, $detail, $event->reviewedBy);
    }

    /** Changes requested on a review request by an admin. */
    #[EventHandler]
    public function reviewRejected(ReviewRejected $event): void
    {
        [$subject, $url] = $this->page($event->scope);
        $detail = array_filter(['scope' => $event->scope, 'note' => $event->note], static fn (string $v): bool => '' !== $v);
        $this->log->record('review.rejected', $subject ?? $event->scope, $url, $detail, $event->reviewedBy);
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

    /** A successful sign-in with client IP and sanitized user-agent summary; alerts on an unseen IP. */
    #[EventHandler]
    public function signedIn(SignedIn $event): void
    {
        $ip = self::cleanIp($event->ip);
        $userAgent = self::cleanUserAgent($event->userAgent);
        $detail = array_filter(
            ['ip' => $ip ?? 'unknown', 'user_agent' => $userAgent],
            static fn (?string $v): bool => null !== $v && '' !== $v,
        );

        $isNewIp = null !== $ip && $this->newSignInMail->enabled() && $this->log->isNewSignInIp($event->userId, $ip);

        $this->log->record('auth.login', self::cleanText($event->email), null, $detail, $event->userId);

        if ($isNewIp) {
            $this->newSignInMail->send($event->email, $ip, $userAgent);
        }
    }

    /** A failed sign-in attempt (email and client IP only, never the password). */
    #[EventHandler]
    public function signInFailed(SignInFailed $event): void
    {
        $this->log->recordUnauthenticated('auth.login_failed', self::cleanText($event->email), [
            'ip' => self::cleanIp($event->ip) ?? 'unknown',
        ]);
    }

    /** A sign-in blocked by throttling (per account or per IP). */
    #[EventHandler]
    public function signInLockedOut(SignInLockedOut $event): void
    {
        $this->log->recordUnauthenticated('auth.lockout', self::cleanText($event->email), [
            'ip' => self::cleanIp($event->ip) ?? 'unknown',
            'scope' => $event->scope,
        ]);
    }

    /** A sign-out. */
    #[EventHandler]
    public function signedOut(SignedOut $event): void
    {
        $this->log->record(
            'auth.logout',
            self::cleanText($event->email),
            null,
            ['ip' => self::cleanIp($event->ip) ?? 'unknown'],
            $event->userId,
        );
    }

    /** A password reset link request. */
    #[EventHandler]
    public function passwordResetRequested(PasswordResetRequested $event): void
    {
        $this->log->recordUnauthenticated('auth.password_reset_requested', self::cleanText($event->email), [
            'ip' => self::cleanIp($event->ip) ?? 'unknown',
        ]);
    }

    /** A completed password reset. */
    #[EventHandler]
    public function passwordResetCompleted(PasswordResetCompleted $event): void
    {
        $this->log->record(
            'auth.password_reset',
            self::cleanText($event->email),
            null,
            ['ip' => self::cleanIp($event->ip) ?? 'unknown'],
            $event->userId,
        );
    }

    /** Strips control characters from an audit subject (such as an e-mail address). */
    private static function cleanText(string $value): string
    {
        $clean = mb_scrub($value, encoding: 'UTF-8');

        return trim((string) preg_replace('/[\x00-\x1f\x7f]+/', replacement: ' ', subject: $clean));
    }

    /** Strips control characters and caps length of a client IP string. */
    private static function cleanIp(?string $ip): ?string
    {
        if (null === $ip) {
            return null;
        }

        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', replacement: '', subject: mb_scrub($ip, encoding: 'UTF-8')));

        return '' === $clean ? null : mb_substr($clean, start: 0, length: 45);
    }

    /** Sanitizes and truncates a User-Agent header to a compact summary. */
    private static function cleanUserAgent(?string $userAgent): ?string
    {
        if (null === $userAgent) {
            return null;
        }

        $clean = strip_tags(mb_scrub($userAgent, encoding: 'UTF-8'));
        $clean = trim((string) preg_replace('/[\x00-\x1f\x7f]+/', replacement: ' ', subject: $clean));
        $clean = (string) preg_replace('/\s{2,}/', replacement: ' ', subject: $clean);

        if ('' === $clean) {
            return null;
        }

        return mb_strlen($clean) > 160 ? mb_substr($clean, start: 0, length: 159) . '…' : $clean;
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
