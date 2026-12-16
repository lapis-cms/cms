<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Audit\AuditLog;
use Lapis\Backup\BackupService;
use Lapis\Paths;
use Lapis\Routing\ApiKey;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Responses\Ok;
use Tempest\Http\Status;
use Tempest\Router\Post;
use Tempest\Router\PreventCrossSiteRequestsMiddleware;
use Throwable;

use function bin2hex;
use function file_get_contents;
use function gmdate;
use function is_file;
use function random_bytes;
use function strlen;
use function Tempest\Clock\now;
use function unlink;

/**
 * POST /_lapis/api/backup/download: streams a fresh `.tar.gz` backup archive
 * for `./lapis pull`.
 *
 * Authenticated strictly via API key (`Authorization: Bearer <key>` or
 * `X-Api-Key: <key>`) matching `LAPIS_PULL_KEY` in `.env` (at least 16
 * characters, comma-separated for rotation). Session cookies are never
 * accepted, and a general `LAPIS_API_KEY` without pull access receives 403.
 */
final readonly class BackupApiController
{
    /** The backup service, site paths (for temporary archive files), and audit log. */
    public function __construct(
        private BackupService $backups,
        private Paths $paths,
        private AuditLog $audit,
    ) {}

    /** Creates a consistent `.tar.gz` backup archive, logs `backup.pulled`, and streams it to the caller. */
    #[Post('/_lapis/api/backup/download', without: [PreventCrossSiteRequestsMiddleware::class])]
    public function download(Request $request): Response
    {
        $denied = $this->authenticate($request);

        if (null !== $denied) {
            return $denied;
        }

        $uploads = EditorApi::flag($request, 'uploads', default: true);
        $timestamp = gmdate('Ymd-His', now()->getTimestamp()->getSeconds());
        $filename = "lapis-pull-{$timestamp}.tar.gz";
        $tempFile = $this->paths->storage('backups', '.pull-' . bin2hex(random_bytes(8)) . '.tar.gz');

        try {
            $this->backups->createArchive($tempFile, $uploads);
            $bytes = file_get_contents($tempFile);

            if (false === $bytes) {
                return $this->error('Could not read backup archive.', Status::INTERNAL_SERVER_ERROR);
            }
        } catch (Throwable) {
            return $this->error('Could not create backup archive.', Status::INTERNAL_SERVER_ERROR);
        } finally {
            $exists = is_file($tempFile);

            if ($exists) {
                unlink($tempFile);
            }
        }

        $this->audit->recordUnauthenticated('backup.pulled', $filename, [
            'uploads' => $uploads,
            'size' => strlen($bytes),
            'ip' => $request->ip,
        ]);

        return new Ok($bytes)
            ->addHeader('Content-Type', 'application/gzip')
            ->addHeader('Content-Disposition', "attachment; filename=\"{$filename}\"")
            ->addHeader('Content-Length', (string) strlen($bytes))
            ->addHeader('Cache-Control', 'private, no-store')
            ->addHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    /** Returns null when authorized with `LAPIS_PULL_KEY`, 403 for a non-pull API key, or 401 otherwise. */
    private function authenticate(Request $request): ?Response
    {
        $pullAuthorized = new ApiKey('LAPIS_PULL_KEY')->accepts($request);

        if ($pullAuthorized) {
            return null;
        }

        $generalAuthorized = new ApiKey()->accepts($request);

        if ($generalAuthorized) {
            return $this->error('This API key does not have backup pull permission. Set LAPIS_PULL_KEY on the server.', Status::FORBIDDEN);
        }

        $given = ApiKey::given($request);

        return $this->error(
            null === $given ? 'Authentication required.' : 'Invalid API key.',
            Status::UNAUTHORIZED,
            ['WWW-Authenticate' => 'Bearer'],
        );
    }

    /**
     * A non-cacheable JSON error response.
     *
     * @param array<string, string> $headers
     */
    private function error(string $message, Status $status, array $headers = []): Response
    {
        $response = new Json(['ok' => false, 'error' => $message], $status)
            ->addHeader('Cache-Control', 'private, no-store')
            ->addHeader('X-Robots-Tag', 'noindex, nofollow');

        foreach ($headers as $name => $value) {
            $response->addHeader($name, $value);
        }

        return PassThroughExceptionRenderer::mark($response);
    }
}
