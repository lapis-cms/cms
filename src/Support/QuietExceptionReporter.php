<?php

declare(strict_types=1);

namespace Lapis\Support;

use Override;
use Tempest\Core\Exceptions\ExceptionReporter;
use Tempest\Core\Exceptions\LoggingExceptionReporter;
use Tempest\Discovery\SkipDiscovery;
use Tempest\Http\HttpRequestFailed;
use Throwable;

/**
 * Logs exceptions like Tempest does, but skips 4xx responses (404 pages,
 * validation errors of the editor API) that Tempest reports as exceptions.
 */
#[SkipDiscovery]
final readonly class QuietExceptionReporter implements ExceptionReporter
{
    /** Tempest's logging reporter, which does the reporting. */
    public function __construct(
        private LoggingExceptionReporter $inner,
    ) {}

    /** Reports everything but a client error (4xx): a 404 is no error of the site. */
    #[Override]
    public function report(Throwable $throwable): void
    {
        $clientError = $throwable instanceof HttpRequestFailed && $throwable->status->isClientError();

        if ($clientError) {
            return;
        }

        $this->inner->report($throwable);
    }
}
