<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\LapisConfig;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Router\Delete;
use Tempest\Router\Post;

use function array_values;
use function preg_match;
use function str_starts_with;
use function strlen;
use function Tempest\Clock\now;
use function Tempest\Intl\translate;

/**
 * Who else has a page open in the editor. Every editor tab sends a heartbeat
 * (about every 15 seconds while visible) and says goodbye when it leaves; a
 * tab not heard from for TTL seconds counts as gone.
 * Editor endpoints: EditorApi checks the sign-in, and the X-Lapis-Token header on writes.
 */
final readonly class PresenceApiController
{
    /** Seconds after its last heartbeat that a tab counts as gone. */
    public const int TTL = 45;

    /** The editor API's checks, who is signed in, the database and the site's languages. */
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private Db $db,
        private LapisConfig $config,
    ) {}

    /**
     * Heartbeat of a tab ({path, locale, tab_id}): the other editors on the same
     * page and language, one per person; `you` marks your own other tabs.
     */
    #[Post('/_lapis/api/presence')]
    public function heartbeat(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $path = EditorApi::string($request, 'path');
        $locale = EditorApi::string($request, 'locale');
        $tab = EditorApi::string($request, 'tab_id');
        $valid = str_starts_with($path, '/') && strlen($path) <= 255 && ('' === $locale || $this->config->hasLocale($locale)) && self::validTab($tab);

        if (! $valid) {
            return EditorApi::error(translate('lapis.http.invalid_page'));
        }

        $userId = (int) $this->auth->id();
        $now = now()->getTimestamp()->getSeconds();

        $this->db->run('DELETE FROM editor_presence WHERE seen_at < ?', [$now - self::TTL]);
        $this->db->upsert(
            'editor_presence',
            ['user_id' => $userId, 'tab_id' => $tab, 'path' => $path, 'locale' => $locale, 'seen_at' => $now],
            ['user_id', 'tab_id'],
            ['path', 'locale', 'seen_at'],
        );

        /** @var list<array{user_id: int|string, name: ?string, email: string}> $rows */
        $rows = $this->db->all(
            'SELECT p.user_id, u.name, u.email FROM editor_presence p JOIN users u ON u.id = p.user_id
             WHERE p.path = ? AND p.locale = ? AND NOT (p.user_id = ? AND p.tab_id = ?) ORDER BY p.seen_at DESC',
            [$path, $locale, $userId, $tab],
        );
        $editors = [];

        foreach ($rows as $row) {
            $editors[(int) $row['user_id']] ??= ['name' => '' === (string) $row['name'] ? $row['email'] : (string) $row['name'], 'you' => (int) $row['user_id'] === $userId];
        }

        return new Json(['ok' => true, 'editors' => array_values($editors)]);
    }

    /** A tab leaves (?tab_id=…): the others stop showing it at once instead of after TTL. */
    #[Delete('/_lapis/api/presence')]
    public function leave(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true);

        if (null !== $denied) {
            return $denied;
        }

        $this->db->run('DELETE FROM editor_presence WHERE user_id = ? AND tab_id = ?', [(int) $this->auth->id(), EditorApi::string($request, 'tab_id')]);

        return new Json(['ok' => true]);
    }

    /**
     * A tab id the editor made (crypto.randomUUID()).
     *
     * @pure
     */
    private static function validTab(string $tab): bool
    {
        return 1 === preg_match('/^[A-Za-z0-9_-]{8,64}$/', $tab);
    }
}
