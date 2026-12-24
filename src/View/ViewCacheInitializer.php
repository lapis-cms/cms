<?php

declare(strict_types=1);

namespace Lapis\View;

use Override;
use Tempest\Container\Container;
use Tempest\Container\Initializer;
use Tempest\Container\Singleton;
use Tempest\View\Initializers\ViewCacheInitializer as TempestViewCacheInitializer;
use Tempest\View\ViewCache;
use Tempest\View\ViewCachePool;

use function Tempest\internal_storage_path;

/**
 * @internal Tempest's view cache, in a folder that cache:clear can replace without breaking
 * the requests being served (see CompiledViews). An initializer, because on the web Tempest
 * makes the view renderer for its error handler while it boots, before Kernel\Configuration.
 */
final readonly class ViewCacheInitializer implements Initializer
{
    /** Discovered after Tempest's own initializer, so it replaces that one. */
    #[Override]
    #[Singleton]
    public function initialize(Container $container): ViewCache
    {
        return new ViewCache(
            enabled: new TempestViewCacheInitializer()->initialize($container)->enabled,
            pool: new ViewCachePool(new CompiledViews(internal_storage_path('views'))->directory()),
        );
    }
}
