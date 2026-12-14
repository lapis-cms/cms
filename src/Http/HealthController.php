<?php

declare(strict_types=1);

namespace Lapis\Http;

use Lapis\Console\Doctor;
use Lapis\Middleware\Maintenance;
use Lapis\Paths;
use Lapis\Routing\ApiKey;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Responses\Json;
use Tempest\Http\Status;
use Tempest\Router\Get;
use Throwable;

use function array_any;
use function array_map;
use function gmdate;
use function is_file;

/**
 * GET /up: the page an uptime monitor pings.
 *
 * Anonymous callers get only `{"status":"ok"}` (200), `{"status":"error"}` (503)
 * or `{"status":"maintenance"}` (503 while `./lapis down` is in effect): never a
 * path, version or error message. A valid API key (LAPIS_API_KEY, as `Authorization:
 * Bearer` or `X-Api-Key`) adds the timestamp and every doctor check. A key that is
 * sent but wrong is a 401. The same checks as `./lapis doctor` decide: any `fail` is a 503.
 */
final readonly class HealthController
{
    /** The doctor, and where the maintenance flag lives. */
    public function __construct(
        private Doctor $doctor,
        private Paths $paths,
    ) {}

    /** 200 when healthy, 503 when not; details only for a valid API key. */
    #[Get('/up')]
    public function __invoke(Request $request): Response
    {
        $detailed = new ApiKey()->accepts($request);
        $sent = null !== ApiKey::given($request);

        if ($sent && ! $detailed) {
            return $this->respond(['status' => 'unauthorized'], Status::UNAUTHORIZED);
        }

        $down = is_file($this->paths->storage(Maintenance::FLAG));

        try {
            $checks = $down ? [] : $this->doctor->checks();
        } catch (Throwable) {
            // A broken database or storage: the details stay out of the answer.
            $checks = [['fail', 'Health', 'the checks could not run']];
        }

        $failed = array_any($checks, /** @param array{0: string, 1: string, 2: string} $check */ static fn (array $check): bool => 'fail' === $check[0]);
        $status = match (true) {
            $down => 'maintenance',
            $failed => 'error',
            default => 'ok',
        };
        $body = ['status' => $status];

        if ($detailed) {
            $body['timestamp'] = gmdate('c');
            $body['checks'] = array_map(
                /**
                 * @param array{0: string, 1: string, 2: string} $check
                 * @return array{status: string, name: string, message: string}
                 */
                static fn (array $check): array => ['status' => $check[0], 'name' => $check[1], 'message' => $check[2]],
                $checks,
            );
        }

        return $this->respond($body, 'ok' === $status ? Status::OK : Status::SERVICE_UNAVAILABLE);
    }

    /**
     * A JSON answer no cache and no search engine keeps.
     *
     * @param array<string, mixed> $body
     */
    private function respond(array $body, Status $status): Response
    {
        return PassThroughExceptionRenderer::mark(
            new Json($body)
                ->setStatus($status)
                ->addHeader('Cache-Control', 'no-store, no-cache, must-revalidate')
                ->addHeader('X-Robots-Tag', 'noindex, nofollow'),
        );
    }
}
