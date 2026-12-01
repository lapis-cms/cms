<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Closure;
use Lapis\SiteCodeWasInvalid;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use Tempest\Container\Container;
use Tempest\Container\Singleton;

use function array_key_exists;
use function array_map;

/**
 * Calls a page file's function. Its parameters are filled by name from the
 * route parameters and the view data ($page, $cms, $site, $params), and by
 * type from the container (Request, Db, Mailer, your own services…).
 */
#[Singleton]
final readonly class HandlerInvoker
{
    /** The container services are taken from. */
    public function __construct(
        private Container $container,
    ) {}

    /**
     * @param array<string, mixed> $named
     */
    public function call(Closure $handler, array $named): mixed
    {
        $arguments = array_map(
            fn (ReflectionParameter $parameter): mixed => $this->argument($parameter, $named),
            new ReflectionFunction($handler)->getParameters(),
        );

        return $handler(...$arguments);
    }

    /**
     * A parameter's value: a route parameter or view variable by its name, a service by its class,
     * its default, or null.
     *
     * @param array<string, mixed> $named
     *
     * @throws SiteCodeWasInvalid none of these fits
     */
    private function argument(ReflectionParameter $parameter, array $named): mixed
    {
        $name = $parameter->getName();
        $type = $parameter->getType();

        if (array_key_exists($name, $named)) {
            return $named[$name];
        }

        if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
            /** @var class-string $class */
            $class = $type->getName();

            return $this->container->get($class);
        }

        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }

        if ($parameter->allowsNull()) {
            return null;
        }

        throw new SiteCodeWasInvalid("Cannot fill parameter \${$name} of a page function: no route parameter, view variable or service by that name or type.");
    }
}
