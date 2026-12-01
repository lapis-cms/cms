<?php

declare(strict_types=1);

namespace Lapis\Middleware;

use Lapis\Auth\Auth;
use Lapis\Http\PassThroughExceptionRenderer;
use Lapis\Paths;
use Override;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\GenericResponse;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\HttpMiddleware;
use Tempest\Router\HttpMiddlewareCallable;

use function file_get_contents;
use function htmlspecialchars;
use function is_array;
use function is_file;
use function is_string;
use function json_decode;
use function ob_end_clean;
use function ob_get_clean;
use function ob_start;
use function Tempest\Container\get;
use function Tempest\Intl\translate;

/**
 * @internal Built in: Lapis runs it on every page.
 *
 * While `./lapis down` is in effect, visitors get a 503 page; editors keep
 * working. Lapis applies it to every page by itself, no file needed.
 * The page: pages/_maintenance.php (plain HTML/PHP), or a built-in text.
 */
// Page middleware, used from _middleware.php files: not a global Tempest middleware.
#[SkipDiscovery]
final readonly class Maintenance implements HttpMiddleware
{
    /** The file in storage/ that switches maintenance on (./lapis down). */
    public const string FLAG = 'maintenance.json';

    /** The maintenance page (503) while the site is down, except for signed-in editors. */
    #[Override]
    public function __invoke(Request $request, HttpMiddlewareCallable $next): Response
    {
        $paths = get(Paths::class);
        $flag = $paths->storage(self::FLAG);
        $down = is_file($flag) && ! get(Auth::class)->check();

        if (! $down) {
            return $next($request);
        }

        /** @var mixed $decoded */
        $decoded = json_decode((string) file_get_contents($flag), associative: true);
        $state = is_array($decoded) ? $decoded : [];
        $message = is_string($state['message'] ?? null) ? $state['message'] : translate('lapis.middleware.site_under_maintenance');
        $template = $paths->pages('_maintenance.php');
        $ownPage = is_file($template);
        $body = $ownPage
            ? (
                /** @param array<array-key, mixed> $_state */
                static function (string $__template, array $_state): string {
                    ob_start();
                    $rendered = false;

                    try {
                        require $__template;
                        $rendered = true;

                        return (string) ob_get_clean();
                    } finally {
                        if (! $rendered) {
                            ob_end_clean();
                        }
                    }
                }
            )($template, $state)
            : '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>'
            . htmlspecialchars(translate('lapis.middleware.maintenance'))
            . '</title>'
            . '<body style="font:18px/1.5 system-ui;max-width:32rem;margin:20vh auto;padding:0 1rem">'
            . '<h1>'
            . htmlspecialchars(translate('lapis.middleware.back_soon'))
            . '</h1><p>'
            . htmlspecialchars($message)
            . '</p>';

        return PassThroughExceptionRenderer::mark(new GenericResponse(
            status: Status::SERVICE_UNAVAILABLE,
            body: $body,
            headers: [
                'Retry-After' => (string) ($state['retry'] ?? 600),
                'Cache-Control' => 'no-store',
                'Content-Type' => 'text/html; charset=utf-8',
            ],
        ));
    }
}
