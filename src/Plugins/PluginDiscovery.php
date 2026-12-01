<?php

declare(strict_types=1);

namespace Lapis\Plugins;

use Override;
use Tempest\Discovery\Discovery;
use Tempest\Discovery\DiscoveryItems;
use Tempest\Discovery\DiscoveryLocation;
use Tempest\Discovery\IsDiscovery;
use Tempest\Reflection\ClassReflector;

/** Finds Plugin classes in the discovered packages. */
final class PluginDiscovery implements Discovery
{
    use IsDiscovery;

    /** The registry the plugin classes go to. */
    public function __construct(
        private readonly PluginRegistry $registry,
    ) {
        // Tempest hands over the cached items with setItems(); until then, none.
        $this->discoveryItems = new DiscoveryItems();
    }

    /** Collects every instantiable Plugin class. */
    #[Override]
    public function discover(DiscoveryLocation $location, ClassReflector $class): void
    {
        $plugin = $class->implements(Plugin::class) && $class->isInstantiable();

        if (! $plugin) {
            return;
        }

        $this->discoveryItems->add($location, $class->getName());
    }

    /** Hands the classes to the registry. */
    #[Override]
    public function apply(): void
    {
        /** @var class-string<Plugin> $class only Plugin classes are added (discover()) */
        foreach ($this->discoveryItems as $class) {
            $this->registry->discovered($class);
        }
    }
}
