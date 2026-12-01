<?php

declare(strict_types=1);

namespace Lapis\Routing;

use Closure;
use ReflectionAttribute;
use ReflectionFunction;
use Tempest\Router\HttpMiddleware;

use function array_keys;
use function array_map;
use function array_push;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_string;
use function strtoupper;

/**
 * The functions of a page file by HTTP method: closures with #[Get],
 * #[Post], #[Method(…)] in a template's setup block, or what a route file
 * returns (a closure without attribute answers GET).
 */
final readonly class Handlers
{
    /** @param array<string, Closure> $byMethod */
    private function __construct(
        public array $byMethod,
    ) {}

    /**
     * From the variables of a template's setup block: only attributed closures count.
     *
     * @param array<array-key, mixed> $variables
     */
    public static function fromVariables(array $variables): self
    {
        $byMethod = [];

        /** @var mixed $value */
        foreach ($variables as $value) {
            if (! $value instanceof Closure) {
                continue;
            }

            foreach (self::methodsOf($value) as $method) {
                $byMethod[$method] ??= $value;
            }
        }

        return new self($byMethod);
    }

    /** From what a route file returns: a closure, a list of closures, or ['POST' => fn …]. */
    public static function fromRouteFile(mixed $returned): self
    {
        $byMethod = [];
        $closures = is_array($returned) ? $returned : [$returned];

        /** @var mixed $closure */
        foreach ($closures as $key => $closure) {
            if (! $closure instanceof Closure) {
                continue;
            }

            $methods = is_string($key) ? [strtoupper($key)] : self::methodsOf($closure);
            $methods = [] === $methods ? ['GET'] : $methods;

            foreach ($methods as $method) {
                $byMethod[$method] ??= $closure;
            }
        }

        return new self($byMethod);
    }

    /** The function that answers an HTTP method, or null. */
    public function for(string $method): ?Closure
    {
        $method = strtoupper($method);

        return $this->byMethod[$method] ?? ('HEAD' === $method ? $this->byMethod['GET'] ?? null : null);
    }

    /** @return list<string> for the Allow header */
    public function allowed(): array
    {
        $methods = array_keys($this->byMethod);

        return in_array('GET', $methods, strict: true) ? array_values(array_unique([...$methods, 'HEAD'])) : $methods;
    }

    /** @return list<string> */
    public static function methodsOf(Closure $closure): array
    {
        $methods = [];

        foreach (new ReflectionFunction($closure)->getAttributes(Method::class, ReflectionAttribute::IS_INSTANCEOF) as $attribute) {
            array_push($methods, ...$attribute->newInstance()->methods);
        }

        return array_values(array_unique($methods));
    }

    /** @return list<HttpMiddleware|string> */
    public static function middlewareOf(Closure $closure): array
    {
        return array_map(
            /** @param ReflectionAttribute<Middleware> $attribute */
            static fn (ReflectionAttribute $attribute): HttpMiddleware|string => $attribute->newInstance()->middleware,
            new ReflectionFunction($closure)->getAttributes(Middleware::class),
        );
    }

    /** The #[ApiKey] of a function, if it has one. */
    public static function apiKeyOf(Closure $closure): ?ApiKey
    {
        return (new ReflectionFunction($closure)->getAttributes(ApiKey::class)[0] ?? null)?->newInstance();
    }

    /** Whether a function has #[CrossSite]: other servers may call it (a webhook). */
    public static function allowsCrossSite(Closure $closure): bool
    {
        return new ReflectionFunction($closure)->getAttributes(CrossSite::class) !== [];
    }
}
