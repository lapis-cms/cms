<?php

declare(strict_types=1);

namespace Lapis\Http;

use InvalidArgumentException;
use Lapis\Auth\Auth;
use Lapis\Database\Db;
use Lapis\Seo\Redirects;
use Lapis\Seo\Sitemap;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Router\Get;
use Tempest\Router\Post;

use function array_column;
use function array_map;

/** Editor API of the SEO panel: redirects, 404 log, duplicate titles. */
final readonly class SeoApiController
{
    /** The editor API's checks and the redirects, sitemap and database the SEO panel shows. */
    // @mago-expect lint:excessive-parameter-list autowired services, never called by hand.
    public function __construct(
        private EditorApi $api,
        private Auth $auth,
        private Redirects $redirects,
        private Sitemap $sitemap,
        private Db $db,
        private PageCache $cache,
    ) {}

    /**
     * The SEO panel: page checks for everyone, redirects and the 404 log for admins.
     *
     * @throws InvalidArgumentException never: iterates configured locales
     */
    #[Get('/_lapis/api/seo')]
    public function overview(Request $request): Response
    {
        $denied = $this->api->deny($request);

        if (null !== $denied) {
            return $denied;
        }

        // Redirects and the 404 log are for admins; the page checks are for everyone.
        $admin = $this->auth->can('redirects');
        $paths = $admin ? array_column($this->sitemap->entries(), 'path') : [];

        return new Json([
            'redirects' => $admin ? $this->redirects->all() : null,
            'notFound' => $admin
                ? array_map(
                    /**
                     * @param array{path: string, hits: int, referrer: ?string, last_at: string} $row
                     * @return array{path: string, hits: int, referrer: ?string, last_at: string, suggestion: ?string}
                     */
                    static fn (array $row): array => [...$row, 'suggestion' => Redirects::suggest($row['path'], $paths)],
                    $this->redirects->notFound(),
                ) : null,
            'duplicateTitles' => $this->db->all(
                // Only aggregates outside the GROUP BY: MySQL and PostgreSQL take nothing else.
                "SELECT MIN(title) AS title, COUNT(*) AS count, {$this->db->groupConcat($this->db->concat("'/'", 'path'), ' ')} AS paths FROM pages
                 WHERE status = 'published' AND title != '' AND deleted_at IS NULL GROUP BY locale, LOWER(title) HAVING COUNT(*) > 1",
            ),
        ]);
    }

    /** Adds a redirect. */
    #[Post('/_lapis/api/redirects')]
    public function add(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'redirects');

        if (null !== $denied) {
            return $denied;
        }

        try {
            $this->redirects->add((string) ($request->body['from'] ?? ''), (string) ($request->body['to'] ?? ''), (int) ($request->body['status'] ?? 301));
        } catch (InvalidArgumentException $exception) {
            return EditorApi::error($exception->getMessage());
        }

        $this->cache->flush();

        return new Json(['ok' => true, 'redirects' => $this->redirects->all()]);
    }

    /** Deletes a redirect. */
    #[Post('/_lapis/api/redirects/delete')]
    public function delete(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'redirects');

        if (null !== $denied) {
            return $denied;
        }

        $this->redirects->delete((string) ($request->body['from'] ?? ''));

        return new Json(['ok' => true, 'redirects' => $this->redirects->all()]);
    }

    /** Drops a path from the 404 log. */
    #[Post('/_lapis/api/not-found/dismiss')]
    public function dismiss(Request $request): Response
    {
        $denied = $this->api->deny($request, write: true, ability: 'redirects');

        if (null !== $denied) {
            return $denied;
        }

        $this->redirects->dismissNotFound((string) ($request->body['path'] ?? ''));

        return new Json(['ok' => true]);
    }
}
