<?php

declare(strict_types=1);

namespace Lapis\Http;

use Override;
use Tempest\Http\GenericResponse;
use Tempest\Http\HttpRequestFailed;
use Tempest\Http\Request;
use Tempest\Http\Response;
use Tempest\Http\Status;
use Tempest\Router\Exceptions\ExceptionRenderer;
use Tempest\Support\Priority;
use Throwable;

/**
 * Tempest turns every 4xx/5xx response into an exception and renders its own
 * error page. Responses built by Lapis (our 404 page, JSON API errors) are
 * complete already, so they are sent as they are.
 */
#[Priority(Priority::HIGHEST)]
final readonly class PassThroughExceptionRenderer implements ExceptionRenderer
{
    /** The header that marks a response to go out as it is. */
    public const string HEADER = 'X-Lapis';

    /** Marks a response (a 404 page, a JSON error) so Tempest sends it unchanged. */
    public static function mark(Response $response): Response
    {
        return $response->addHeader(self::HEADER, '1');
    }

    /** Whether the exception carries a marked response. */
    #[Override]
    public function canRender(Throwable $throwable, Request $request): bool
    {
        return $throwable instanceof HttpRequestFailed && $throwable->cause instanceof Response && $throwable->cause->getHeader(self::HEADER) !== null;
    }

    /** The marked response itself. */
    #[Override]
    public function render(Throwable $throwable): Response
    {
        // Only after canRender(): the cause is the marked response.
        $cause = $throwable instanceof HttpRequestFailed ? $throwable->cause : null;

        return $cause instanceof Response ? $cause->removeHeader(self::HEADER) : new GenericResponse(Status::INTERNAL_SERVER_ERROR);
    }
}
