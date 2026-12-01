<?php

declare(strict_types=1);

namespace Lapis\Assets;

use Override;
use Tempest\Container\Container;
use Tempest\Container\Initializer;
use Tempest\Container\Singleton;

final readonly class HttpFetcherInitializer implements Initializer
{
    /** Lapis's fetcher, on Tempest's HTTP client (tests swap in a fake). */
    #[Override]
    #[Singleton]
    public function initialize(Container $container): HttpFetcher
    {
        return new TempestHttpFetcher();
    }
}
